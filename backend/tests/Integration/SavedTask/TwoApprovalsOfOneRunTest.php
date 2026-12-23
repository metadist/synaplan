<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\Approval;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Message\ResumeSavedTaskRunCommand;
use App\Repository\ApprovalRepository;
use App\Repository\ConfigRepository;
use App\Repository\UserRepository;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Tool\ApprovalExpiryService;
use App\Service\Tool\ApprovalReference;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\UnapprovedTaskRun;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Two steps of one run wait for an approval at the same time. The owner
 * answers them in any order; the run, its history, the cards in the chat and
 * the approvals tell the same story.
 */
final class TwoApprovalsOfOneRunTest extends KernelTestCase
{
    use SavedTaskRunFixtures;

    private const QUEUE = 'async_ai_high';

    private User $owner;
    private SavedTask $task;
    private SavedTaskRun $run;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->owner = $this->taskOwner('two-approvals');
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $this->owner->getId(), ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_APPROVALS_ENABLED, '1');
        // A calendar step only takes a time that the task itself says.
        $this->task = $this->taskWithSteps($this->owner, 'Team round and review on January 11, 2027 at 10:00 am, 30 minutes', [
            self::appointment('n1', 'Team round'),
            self::appointment('n2', 'Review'),
        ], null);
        $this->run = $this->runTask($this->task);
        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $this->run->getStatus(), (string) $this->run->getError());
        self::assertSame(['n1' => 'pending', 'n2' => 'pending'], $this->answers());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function orders(): iterable
    {
        yield 'the first step first' => ['n1', 'n2'];
        yield 'the second step first' => ['n2', 'n1'];
    }

    #[DataProvider('orders')]
    public function testApprovedInAnyOrderEachStepRunsOnce(string $first, string $second): void
    {
        $this->approve($first);

        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $this->current()->getStatus());
        self::assertSame($second, $this->current()->getWaitingNode());
        self::assertSame([$first => 'executed', $second => 'pending'], $this->answers($first));
        self::assertSame([$first => 'done', $second => 'waiting_approval'], $this->cards($first));

        $this->approve($second);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $this->current()->getStatus(), (string) $this->current()->getError());
        self::assertSame(['n1' => 'executed', 'n2' => 'executed'], $this->answers());
        self::assertSame(['n1' => 'done', 'n2' => 'done'], $this->cards());
        self::assertCount(2, $this->em->getRepository(File::class)->findBy(['userId' => $this->owner->getId()]), 'one calendar file for each step');
    }

    #[DataProvider('orders')]
    public function testARejectedStepEndsTheRunAndNothingWaitsAnyMore(string $approved, string $rejected): void
    {
        $this->approve($approved);
        $this->reject($rejected);

        $sentence = 'The step was rejected, so it did not run.';
        self::assertSame([SavedTaskRun::STATUS_FAILED, $sentence], [$this->current()->getStatus(), $this->current()->getError()]);
        self::assertSame([$approved => 'executed', $rejected => 'rejected'], $this->answers($approved));
        self::assertSame([$approved => 'done', $rejected => 'skipped'], $this->cards($approved));
        self::assertSame($sentence, $this->replyOf($this->task), 'The chat says why the run ended.');
    }

    public function testARejectionClosesTheOtherRequest(): void
    {
        $this->reject('n1');

        self::assertSame(SavedTaskRun::STATUS_FAILED, $this->current()->getStatus());
        self::assertSame(['n1' => 'rejected', 'n2' => 'expired'], $this->answers());
        self::assertSame(['n1' => 'skipped', 'n2' => 'skipped'], $this->cards());
    }

    /** Both answers can be in the queue before a worker takes the first one. */
    public function testAnAnswerThatArrivesAfterTheRunEndedStartsNothing(): void
    {
        $late = $this->answer('n2', true);
        $this->reject('n1');
        $this->deliver('n2', $late);

        self::assertSame(['n1' => 'rejected', 'n2' => 'failed'], $this->answers());
        self::assertSame(['n1' => 'skipped', 'n2' => 'skipped'], $this->cards());
        self::assertSame(SavedTaskRun::STATUS_FAILED, $this->current()->getStatus());
    }

    /** Answered while a worker had the run: it hands the answer on when it is done. */
    public function testAnAnswerGivenMeanwhileIsTakenUp(): void
    {
        $this->answer('n2', true);
        $this->approve('n1');

        $handedOn = $this->handedOn();
        self::assertCount(1, $handedOn);
        self::assertSame('n2', $handedOn[0]->nodeId);
        $this->deliver('n2', $handedOn[0]->approvalId);
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $this->current()->getStatus(), (string) $this->current()->getError());
        self::assertSame(['n1' => 'executed', 'n2' => 'executed'], $this->answers());
    }

    /** The worker died after it started the step: nobody knows whether the step did its work. */
    public function testAStepWhoseWorkerDiedEndsTheRunAndIsNotStartedAgain(): void
    {
        $this->answer('n2', true);
        self::assertTrue(static::getContainer()->get(TaskPlanStore::class)->claimWaiting((int) $this->run->getMessageId(), 'n2'));
        self::assertFalse(static::getContainer()->get(TaskPlanStore::class)->claimWaiting((int) $this->run->getMessageId(), 'n2'));

        static::getContainer()->get(ApprovalExpiryService::class)->sweep(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $handedOn = $this->handedOn();
        self::assertCount(1, $handedOn);
        $this->deliver('n2', $handedOn[0]->approvalId);

        $sentence = 'The step was started, but its result was not saved. Check it before you start the task again.';
        self::assertSame([SavedTaskRun::STATUS_FAILED, $sentence], [$this->current()->getStatus(), $this->current()->getError()]);
        self::assertSame($sentence, $this->replyOf($this->task));
        self::assertSame(['n1' => 'expired', 'n2' => 'failed'], $this->answers());
        self::assertSame(['n1' => 'skipped', 'n2' => 'failed'], $this->cards());
        self::assertSame([], $this->em->getRepository(File::class)->findBy(['userId' => $this->owner->getId()]));
    }

    /** The other request is answered while the lost step still counts as started. */
    public function testAnAnswerAfterAWorkerDiedDoesNotCompleteTheRun(): void
    {
        $this->answer('n2', true);
        static::getContainer()->get(TaskPlanStore::class)->claimWaiting((int) $this->run->getMessageId(), 'n2');
        $this->approve('n1');

        self::assertSame([SavedTaskRun::STATUS_FAILED, 'The step was started, but its result was not saved. Check it before you start the task again.'], [$this->current()->getStatus(), $this->current()->getError()]);
        self::assertSame(['n1' => 'failed', 'n2' => 'failed'], $this->answers());
        self::assertSame(['n1' => 'skipped', 'n2' => 'failed'], $this->cards());
        self::assertSame([], $this->em->getRepository(File::class)->findBy(['userId' => $this->owner->getId()]));
    }

    public function testARejectionAfterAWorkerDiedLeavesNoStepAtWork(): void
    {
        $this->answer('n2', true);
        static::getContainer()->get(TaskPlanStore::class)->claimWaiting((int) $this->run->getMessageId(), 'n2');
        $this->reject('n1');

        self::assertSame(SavedTaskRun::STATUS_FAILED, $this->current()->getStatus());
        self::assertSame(['n1' => 'rejected', 'n2' => 'failed'], $this->answers());
        self::assertSame(['n1' => 'skipped', 'n2' => 'failed'], $this->cards());
    }

    /**
     * @return array<string, mixed>
     */
    private static function appointment(string $id, string $title): array
    {
        return ['id' => $id, 'capability' => 'calendar_event', 'depends_on' => [], 'inputs' => [], 'params' => [
            'title' => $title,
            'start' => '2027-01-11T10:00:00',
            'timezone' => 'Europe/Berlin',
            'duration_minutes' => 30,
        ]];
    }

    private function approve(string $nodeId): void
    {
        $this->deliver($nodeId, $this->answer($nodeId, true));
    }

    private function reject(string $nodeId): void
    {
        $approval = static::getContainer()->get(ApprovalRepository::class)->find($this->answer($nodeId, false));
        self::assertInstanceOf(Approval::class, $approval);
        static::getContainer()->get(UnapprovedTaskRun::class)->rejected($approval);
        $this->em->clear();
    }

    private function answer(string $nodeId, bool $approve): int
    {
        $service = static::getContainer()->get(ApprovalService::class);
        $owner = static::getContainer()->get(UserRepository::class)->find($this->owner->getId());
        self::assertInstanceOf(User::class, $owner);
        $id = (int) $this->approvals()[$nodeId]->getId();
        $approve ? $service->approve($id, $owner) : $service->reject($id, $owner);
        $this->em->clear();

        return $id;
    }

    /** What the worker does with the answer it takes from the queue. */
    private function deliver(string $nodeId, int $approvalId): void
    {
        static::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ResumeSavedTaskRunCommand((int) $this->run->getId(), $nodeId, $approvalId),
            [new ReceivedStamp(self::QUEUE)],
        );
        $this->em->clear();
    }

    /**
     * @return list<ResumeSavedTaskRunCommand>
     */
    private function handedOn(): array
    {
        $transport = static::getContainer()->get('messenger.transport.'.self::QUEUE);
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $handedOn = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof ResumeSavedTaskRunCommand) {
                $handedOn[] = $message;
            }
        }

        return $handedOn;
    }

    private function current(): SavedTaskRun
    {
        $this->em->clear();
        $run = $this->em->find(SavedTaskRun::class, $this->run->getId());
        self::assertInstanceOf(SavedTaskRun::class, $run);

        return $run;
    }

    /**
     * @return array<string, Approval>
     */
    private function approvals(): array
    {
        $this->em->clear();
        $approvals = [];
        foreach (static::getContainer()->get(ApprovalRepository::class)->findBy(['ownerId' => $this->owner->getId()], ['id' => 'ASC']) as $approval) {
            $approvals[(string) ApprovalReference::parse($approval->getRequestedBy())->nodeId] = $approval;
        }

        return $approvals;
    }

    /**
     * @return array<string, string> the state of each request, by step
     */
    private function answers(string $first = 'n1'): array
    {
        return self::from($first, array_map(static fn (Approval $approval): string => $approval->getStatus(), $this->approvals()));
    }

    /**
     * @return array<string, string> the state of each step, the same in the chat and in the history
     */
    private function cards(string $first = 'n1'): array
    {
        $history = array_column($this->current()->getPlanSnapshot()['cards'] ?? [], 'state', 'nodeId');
        $question = $this->em->find(Message::class, $this->current()->getMessageId());
        self::assertInstanceOf(Message::class, $question);
        $drawn = [];
        foreach ($this->em->getRepository(Message::class)->findBy(['trackingId' => $question->getTrackingId(), 'direction' => 'OUT']) as $reply) {
            $plan = json_decode((string) $reply->getMeta('task_plan'), true);
            if (is_array($plan['cards'] ?? null)) {
                $drawn[] = array_column($plan['cards'], 'state', 'nodeId');
            }
        }
        self::assertSame([$history], $drawn, 'The chat and the history show the same steps.');

        return self::from($first, $history);
    }

    /**
     * @param array<string, string> $states
     *
     * @return array<string, string>
     */
    private static function from(string $first, array $states): array
    {
        return [$first => $states[$first] ?? 'missing'] + $states;
    }
}
