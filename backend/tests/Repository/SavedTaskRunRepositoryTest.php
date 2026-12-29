<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Approval;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Repository\ApprovalRepository;
use App\Repository\SavedTaskRunRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Exception\EntityManagerClosed;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SavedTaskRunRepositoryTest extends KernelTestCase
{
    public function testFailAbandonedOnlyTouchesRunsOlderThanTheCutoff(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $repo = $container->get(SavedTaskRunRepository::class);
        $connection = $container->get(Connection::class);
        $taskId = random_int(900_000_000, 999_999_999);

        $old = $this->runningRun($repo, $taskId);
        $fresh = $this->runningRun($repo, $taskId);
        $connection->executeStatement(
            'UPDATE BSAVEDTASK_RUNS SET BSTARTED = :started WHERE BID = :id',
            ['started' => gmdate('Y-m-d H:i:s', time() - 3600), 'id' => $old],
        );

        self::assertTrue($repo->hasActiveRunForTask($taskId));

        $cutoff = new \DateTimeImmutable('-30 minutes', new \DateTimeZone('UTC'));
        self::assertSame(1, $repo->failAbandoned($cutoff, 'interrupted'));

        $statuses = $connection->fetchAllKeyValue(
            'SELECT BID, BSTATUS FROM BSAVEDTASK_RUNS WHERE BSAVEDTASKID = :task',
            ['task' => $taskId],
        );
        self::assertSame(SavedTaskRun::STATUS_FAILED, $statuses[$old]);
        self::assertSame(SavedTaskRun::STATUS_RUNNING, $statuses[$fresh]);
        self::assertSame('interrupted', $connection->fetchOne('SELECT BERROR FROM BSAVEDTASK_RUNS WHERE BID = :id', ['id' => $old]));
        self::assertTrue($repo->hasActiveRunForTask($taskId), 'the fresh run is still active');

        $connection->executeStatement('DELETE FROM BSAVEDTASK_RUNS WHERE BSAVEDTASKID = :task', ['task' => $taskId]);
        self::assertFalse($repo->hasActiveRunForTask($taskId));
    }

    public function testAbandonedRunsCanBeEndedOwnerByOwner(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $repo = $container->get(SavedTaskRunRepository::class);
        $connection = $container->get(Connection::class);
        $em = $container->get('doctrine')->getManager();
        [$ada, $ben] = [random_int(900_000_000, 949_999_999), random_int(950_000_000, 999_999_999)];
        $runs = [];
        foreach (['ada' => $ada, 'ben' => $ben] as $name => $ownerId) {
            $task = new SavedTask($ownerId, 1, 'Abandoned run of '.$name);
            $em->persist($task);
            $em->flush();
            $runs[$name] = $this->runningRun($repo, (int) $task->getId());
        }
        // A run whose task was deleted has no owner.
        $runs['nobody'] = $this->runningRun($repo, random_int(900_000_000, 999_999_999));
        $connection->executeStatement(
            'UPDATE BSAVEDTASK_RUNS SET BSTARTED = :started WHERE BID IN (:ada, :ben, :nobody)',
            ['started' => gmdate('Y-m-d H:i:s', time() - 3600)] + $runs,
        );
        $cutoff = new \DateTimeImmutable('-30 minutes', new \DateTimeZone('UTC'));

        try {
            $owners = $repo->ownersOfAbandoned($cutoff);
            self::assertContains($ada, $owners);
            self::assertContains($ben, $owners);

            self::assertSame(0, $repo->failAbandoned($cutoff, 'nobody asked', []));
            self::assertSame(1, $repo->failAbandoned($cutoff, 'unterbrochen', [$ada]));
            self::assertSame(1, $repo->failAbandoned($cutoff, 'interrupted', [$ben]));
            self::assertSame(1, $repo->failAbandoned($cutoff, 'left over'));

            self::assertSame(
                ['ada' => 'unterbrochen', 'ben' => 'interrupted', 'nobody' => 'left over'],
                array_map(static fn (int $id): string => (string) $connection->fetchOne(
                    'SELECT BERROR FROM BSAVEDTASK_RUNS WHERE BID = :id AND BSTATUS = :failed',
                    ['id' => $id, 'failed' => SavedTaskRun::STATUS_FAILED],
                ), $runs),
            );
            self::assertNotContains($ada, $repo->ownersOfAbandoned($cutoff));
        } finally {
            $connection->executeStatement('DELETE FROM BSAVEDTASK_RUNS WHERE BID IN (:ada, :ben, :nobody)', $runs);
            $connection->executeStatement('DELETE FROM BSAVEDTASKS WHERE BOWNERID IN (:ada, :ben)', ['ada' => $ada, 'ben' => $ben]);
        }
    }

    public function testExpireIfPendingWinsOnlyOnce(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $approvals = $container->get(ApprovalRepository::class);
        $connection = $container->get(Connection::class);

        $approval = new Approval(random_int(900_000_000, 999_999_999), 'task_run:1:n1', 'mcp:1:create', 'write', time() - 10);
        $approval->setArgs(['subject' => 'Offer', 'items' => [], 'price' => 1.0]);
        $approval->sealArgs('v2:sealed');
        $approvals->save($approval);
        $id = (int) $approval->getId();

        self::assertTrue($approvals->expireIfPending($id, time()));
        self::assertFalse($approvals->expireIfPending($id, time()), 'a second sweep must not expire it again');
        self::assertSame(Approval::STATUS_EXPIRED, $connection->fetchOne('SELECT BSTATUS FROM BAPPROVALS WHERE BID = :id', ['id' => $id]));
        self::assertSame(['subject' => 'Offer', 'items' => [], 'price' => 1.0], json_decode((string) $connection->fetchOne('SELECT BARGS FROM BAPPROVALS WHERE BID = :id', ['id' => $id]), true));

        $connection->executeStatement('DELETE FROM BAPPROVALS WHERE BID = :id', ['id' => $id]);
    }

    public function testOnlyRunsThatStillWaitAndHaveARecentAnswerAreFound(): void
    {
        self::bootKernel();
        $repo = static::getContainer()->get(SavedTaskRunRepository::class);
        $approvals = static::getContainer()->get(ApprovalRepository::class);
        $taskId = random_int(900_000_000, 999_999_999);
        [$rejected, $approved, $unanswered, $ofAChat] = array_map(fn (): int => $this->waitingRun($repo, $taskId), range(1, 4));
        $running = $this->runningRun($repo, $taskId);

        $this->approval($approvals, "task_run:$rejected:n1", Approval::STATUS_REJECTED);
        $this->approval($approvals, "task_run:$approved:n1", Approval::STATUS_APPROVED);
        $this->approval($approvals, "task_run:$unanswered:n2", Approval::STATUS_PENDING);
        $this->approval($approvals, "task_run:{$unanswered}0:n1", Approval::STATUS_REJECTED);
        $this->approval($approvals, "task_run:$running:n1", Approval::STATUS_REJECTED);
        $this->approval($approvals, "chat:$ofAChat", Approval::STATUS_REJECTED);

        self::assertSame([$rejected, $approved], $repo->findWaitingWithAnswer(time() - 60));
        self::assertSame([], $repo->findWaitingWithAnswer(time() + 60), 'an older answer stays history');
    }

    /** Approved, but never run: the row stays as it is and only forgets the encrypted copy. */
    public function testOnlyAnApprovalUnusedForLongForgetsItsArguments(): void
    {
        self::bootKernel();
        $approvals = static::getContainer()->get(ApprovalRepository::class);
        $connection = static::getContainer()->get(Connection::class);
        $owner = random_int(900_000_000, 999_999_999);
        $ids = [];
        foreach (['unused' => time() - 100_000, 'recent' => time() - 10] as $name => $expiresAt) {
            $approval = new Approval($owner, 'chat_run:1', 'mcp:1:create', 'write', $expiresAt);
            $approval->setArgs(['subject' => 'Offer']);
            $approval->sealArgs('v2:sealed');
            $approval->markApproved($owner);
            $approvals->save($approval);
            $ids[$name] = (int) $approval->getId();
        }

        $approvals->forgetArgsOfUnusedApprovals(time() - 86_400);

        $row = static fn (int $id): array => (array) $connection->fetchAssociative('SELECT BSTATUS, BARGS FROM BAPPROVALS WHERE BID = :id', ['id' => $id]);
        self::assertSame(Approval::STATUS_APPROVED, $row($ids['unused'])['BSTATUS']);
        self::assertSame(['subject' => 'Offer'], json_decode((string) $row($ids['unused'])['BARGS'], true));
        self::assertSame(['subject' => 'Offer', Approval::ARGS_SEALED => 'v2:sealed'], json_decode((string) $row($ids['recent'])['BARGS'], true));
        $connection->executeStatement('DELETE FROM BAPPROVALS WHERE BOWNERID = :owner', ['owner' => $owner]);
    }

    public function testTheOpenRequestsOfOneRequesterAreFound(): void
    {
        self::bootKernel();
        $approvals = static::getContainer()->get(ApprovalRepository::class);
        $requester = 'chat_run:'.random_int(900_000_000, 999_999_999);
        $open = [];
        foreach ([Approval::STATUS_APPROVED, Approval::STATUS_REJECTED, Approval::STATUS_PENDING] as $status) {
            $id = $this->approval($approvals, $requester, $status);
            if (Approval::STATUS_REJECTED !== $status) {
                $open[] = $id;
            }
        }
        $this->approval($approvals, $requester.'0', Approval::STATUS_PENDING);

        self::assertSame($open, array_map(static fn (Approval $a): ?int => $a->getId(), $approvals->findOpenForRequestedBy($requester)));
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function requestsOfAnEndedRun(): iterable
    {
        yield 'nobody answered' => [Approval::STATUS_PENDING, true, Approval::STATUS_EXPIRED];
        yield 'approved, not run yet' => [Approval::STATUS_APPROVED, true, Approval::STATUS_FAILED];
        yield 'rejected' => [Approval::STATUS_REJECTED, false, Approval::STATUS_REJECTED];
    }

    #[DataProvider('requestsOfAnEndedRun')]
    public function testARequestIsClosedOnceAndKeepsAnAnswerItHas(string $status, bool $closes, string $after): void
    {
        self::bootKernel();
        $approvals = static::getContainer()->get(ApprovalRepository::class);
        $approval = $approvals->find($this->approval($approvals, 'task_run:'.random_int(900_000_000, 999_999_999).':n1', $status));
        self::assertInstanceOf(Approval::class, $approval);
        $approval->sealArgs('v2:sealed');
        $approvals->save($approval);

        self::assertSame($closes, $approvals->closeIfOpen($approval, 'The run ended.'));
        self::assertSame($closes ? null : 'v2:sealed', $approval->getSealedArgs());
        self::assertFalse($approvals->closeIfOpen($approval, 'Again.'));
        self::assertSame([$after, $closes ? 'The run ended.' : null], [$approval->getStatus(), $approval->getResultRef()]);
    }

    public function testTheRequestsOfOneRunAreFoundByTheirState(): void
    {
        self::bootKernel();
        $repo = static::getContainer()->get(SavedTaskRunRepository::class);
        $approvals = static::getContainer()->get(ApprovalRepository::class);
        $run = $this->waitingRun($repo, random_int(900_000_000, 999_999_999));
        $pending = $this->approval($approvals, "task_run:$run:n1", Approval::STATUS_PENDING);
        $approved = $this->approval($approvals, "task_run:$run:n2", Approval::STATUS_APPROVED);
        $rejected = $this->approval($approvals, "task_run:$run:n3", Approval::STATUS_REJECTED);
        $this->approval($approvals, "task_run:{$run}0:n1", Approval::STATUS_PENDING);
        $ids = static fn (array $rows): array => array_map(static fn (Approval $a): int => (int) $a->getId(), $rows);

        self::assertSame([$pending, $approved], $ids($approvals->findOpenOfRun($run)));
        self::assertSame([$approved, $rejected], $ids($approvals->findAnsweredOfRun($run)));
        self::assertNotContains($pending, $ids($approvals->findPendingOfEndedRuns(1000)));
        $ended = $repo->find($run);
        self::assertInstanceOf(SavedTaskRun::class, $ended);
        $repo->save($ended->markFailed('Ended'));
        self::assertContains($pending, $ids($approvals->findPendingOfEndedRuns(1000)));
    }

    /** A second try on the same entities would believe that the end of the run is stored. */
    public function testAnEndThatIsNotStoredLeavesTheRunWaitingAndCannotBeWrittenOver(): void
    {
        self::bootKernel();
        $repo = static::getContainer()->get(SavedTaskRunRepository::class);
        $id = $this->waitingRun($repo, random_int(900_000_000, 999_999_999));
        $run = $repo->find($id);
        self::assertInstanceOf(SavedTaskRun::class, $run);

        try {
            $repo->atOnce(static function () use ($repo, $run): never {
                $repo->save($run->markFailed('Ended'));

                throw new \RuntimeException('The database is gone');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('The database is gone', $e->getMessage());
        }

        $stored = static::getContainer()->get(Connection::class)->fetchOne('SELECT BSTATUS FROM BSAVEDTASK_RUNS WHERE BID = :id', ['id' => $id]);
        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $stored);
        $this->expectException(EntityManagerClosed::class);
        $repo->save($run);
    }

    private function approval(ApprovalRepository $approvals, string $requestedBy, string $status): int
    {
        $approval = new Approval(random_int(900_000_000, 999_999_999), $requestedBy, 'mcp:1:create', 'write', time() + 3600);
        match ($status) {
            Approval::STATUS_REJECTED => $approval->markRejected(1),
            Approval::STATUS_APPROVED => $approval->markApproved(1),
            default => null,
        };
        $approvals->save($approval);

        return (int) $approval->getId();
    }

    private function waitingRun(SavedTaskRunRepository $repo, int $taskId): int
    {
        $run = (new SavedTaskRun($taskId, 'schedule'))->markWaitingApproval('n1');
        $repo->save($run);

        return (int) $run->getId();
    }

    private function runningRun(SavedTaskRunRepository $repo, int $taskId): int
    {
        $run = new SavedTaskRun($taskId, 'schedule');
        $run->markRunning();
        $repo->save($run);

        return (int) $run->getId();
    }
}
