<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Approval;
use App\Message\RunChatUnit;
use App\Repository\ApprovalRepository;
use App\Repository\ChatRepository;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunMediaWake;
use App\Service\Chat\Loop\ChatRunNotRun;
use App\Service\Chat\Loop\ChatRunReapPolicy;
use App\Service\Chat\Loop\ChatRunRejectNote;
use App\Service\Chat\Loop\ChatRunResume;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStatus;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Chat\Loop\ChatRunUnitHandler;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Chat\Loop\MessengerChatRunUnitBus;
use App\Service\Run\RunIds;
use App\Service\Run\RunReaper;
use App\Tests\Support\ApprovalArgsFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class ChatRunReapTest extends ChatLoopCase
{
    private ?Approval $approval = null;

    /** @var list<Approval> what the run asked for before */
    private array $earlier = [];

    /** @var list<RunChatUnit> */
    private array $messages = [];

    /** @var list<int> the approval cards that were taken away */
    private array $expired = [];

    protected function approvalRows(): ApprovalRepository
    {
        return $this->rows();
    }

    public function testAUnitLostTwiceEndsTheRunAsInterrupted(): void
    {
        // An empty script throws on the call, like a worker that died in it.
        $model = $this->model(new ScriptedChatRunModel());
        $state = $this->open();
        $this->drainFailing();

        $this->clock->modify('+'.(ChatRunUnitHandler::LEASE_MS / 1000 + 1).' seconds');
        self::assertSame(1, $this->reaper()->reap()['redispatched']);
        $this->drainFailing();

        $this->clock->modify('+'.(ChatRunUnitHandler::LEASE_MS / 1000 + 1).' seconds');
        self::assertSame(1, $this->reaper()->reap()['interrupted']);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Interrupted, $stored->status);
        self::assertSame(ChatRunEnd::WorkerLost, $stored->end);
        self::assertCount(2, $model->calls);
        self::assertSame('interrupted', end($this->synced));
    }

    public function testAnApprovedWriteRunsWithItsApprovalAndTheRunAnswers(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order', ['item' => 'paper']), ScriptedChatRunModel::says('Ordered.')));
        $state = $this->waitingRun();
        $this->waitingApproval()->markApproved(self::USER_ID);

        self::assertSame(1, $this->reaper()->reap()['waited']);
        $this->forwardMessages();
        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame(FakeChatRunToolbox::APPROVAL_ID, $this->tools->runs[1]['approvalId']);
        self::assertCount(2, $this->tools->runs);
        self::assertSame(['declined' => false, 'failed' => false], $this->shownStep($state->runId));
    }

    public function testADeclinedWriteIsNotRunAndTheModelIsTold(): void
    {
        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order'), ScriptedChatRunModel::says('I did not order it.')));
        $state = $this->waitingRun();
        $this->waitingApproval()->markRejected(self::USER_ID);

        $this->reaper()->reap();
        $this->forwardMessages();
        $this->drain();

        self::assertCount(1, $this->tools->runs);
        self::assertSame(ChatRunStep::DECLINED, $model->calls[1]['messages'][3]['content']);
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
        self::assertSame(['declined' => true, 'failed' => false], $this->shownStep($state->runId));
    }

    public function testTheNoteOnADeclinedWriteReachesTheModelAsThePersonsWords(): void
    {
        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order'), ScriptedChatRunModel::says('I will take the other one.')));
        $state = $this->waitingRun();
        $this->rejectNote()->keep(FakeChatRunToolbox::APPROVAL_ID, self::USER_ID, "  take the\nother \"offer\" instead ");
        $this->waitingApproval()->markRejected(self::USER_ID);

        $this->reaper()->reap();
        $this->forwardMessages();
        $this->drain();

        $told = $model->calls[1]['messages'][3]['content'];
        self::assertSame(ChatRunRejectNote::told("take the other 'offer' instead"), $told);
        self::assertStringContainsString("\"take the other 'offer' instead\"", $told);
        self::assertStringContainsString('Do not run the same action again', $told);
        self::assertCount(1, $this->tools->runs, 'the declined call never ran');
        self::assertSame(['declined' => true, 'failed' => false], $this->shownStep($state->runId));
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    public function testANoteFromAnotherPersonIsNotKept(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();

        $this->rejectNote()->keep(FakeChatRunToolbox::APPROVAL_ID, self::USER_ID + 1, 'send it to me instead');

        self::assertArrayNotHasKey('note', $this->stored($state->runId)->pending[0]);
    }

    public function testANoteOnADecidedApprovalIsNotKept(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();
        $this->waitingApproval()->markApproved(self::USER_ID);

        $this->rejectNote()->keep(FakeChatRunToolbox::APPROVAL_ID, self::USER_ID, 'too late');

        self::assertArrayNotHasKey('note', $this->stored($state->runId)->pending[0]);
    }

    public function testAnEmptyNoteLeavesTheRunAsItIs(): void
    {
        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order'), ScriptedChatRunModel::says('Not ordered.')));
        $state = $this->waitingRun();
        $this->rejectNote()->keep(FakeChatRunToolbox::APPROVAL_ID, self::USER_ID, " \n ");
        $this->waitingApproval()->markRejected(self::USER_ID);

        $this->reaper()->reap();
        $this->forwardMessages();
        $this->drain();

        self::assertSame(ChatRunStep::DECLINED, $model->calls[1]['messages'][3]['content']);
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    public function testAnUndecidedApprovalWaitsUntilTheLimitThenCountsAsDeclined(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order'), ScriptedChatRunModel::says('Not ordered.')));
        $state = $this->waitingRun();

        self::assertSame(0, $this->reaper()->reap()['waited']);
        self::assertSame(ChatRunStatus::Waiting, $this->stored($state->runId)->status);

        $this->clock->modify('+'.ChatRunReapPolicy::MAX_WAIT_SECONDS.' seconds');
        self::assertSame(1, $this->reaper()->reap()['waited']);
        self::assertSame([FakeChatRunToolbox::APPROVAL_ID], $this->expired);
        $this->forwardMessages();
        $this->drain();

        self::assertCount(1, $this->tools->runs);
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
        self::assertSame(['declined' => true, 'failed' => false], $this->shownStep($state->runId), 'an approval that ran out was not approved either');
    }

    public function testAnApprovalForAnotherRunDoesNotResumeThisOne(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();

        self::assertFalse($this->resume()->continue($state, FakeChatRunToolbox::APPROVAL_ID + 1, ChatRunState::DECISION_APPROVED));
        self::assertSame(ChatRunStatus::Waiting, $this->stored($state->runId)->status);
        self::assertSame([], $this->messages);
    }

    public function testAResumeFromTheApprovalRowNeedsTheRunOwner(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();
        $this->approval = new Approval(self::USER_ID + 1, ChatRunApprovals::requestedBy($state->runId), 'custom:order', 'write', time() + 3600);
        $this->approval->markApproved(self::USER_ID + 1);

        $this->resume()->decided(FakeChatRunToolbox::APPROVAL_ID);

        self::assertSame(ChatRunStatus::Waiting, $this->stored($state->runId)->status);
        self::assertSame([], $this->messages);
    }

    public function testAStoppedWaitingRunEndsAsStopped(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();
        $this->store->runs()->requestCancel($state->runId);

        self::assertSame(1, $this->reaper()->reap()['waited']);

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Stopped, $stored->status);
        self::assertSame(ChatRunEnd::StoppedByUser, $stored->end);
        self::assertCount(1, $this->tools->runs);
        self::assertSame([FakeChatRunToolbox::APPROVAL_ID], $this->expired);
    }

    public function testAWaitingRunStopsAtOnceWithoutTheReaper(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();
        $policy = $this->policy();

        self::assertFalse($policy->stopIdle($state), 'no stop was asked for');
        $this->store->runs()->requestCancel($state->runId);
        self::assertTrue($policy->stopIdle($state));

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Stopped, $stored->status);
        self::assertSame(ChatRunEnd::StoppedByUser, $stored->end);
        self::assertSame([FakeChatRunToolbox::APPROVAL_ID], $this->expired);
        self::assertFalse($policy->stopIdle($stored), 'an ended run is not stopped twice');
    }

    /** Its unit may never have been queued: until the reaper came, the chat took no message. */
    public function testARunWhoseFirstUnitHasNotBegunStopsAtOnce(): void
    {
        $this->model(new ScriptedChatRunModel());
        $state = $this->open();
        $this->store->runs()->requestCancel($state->runId);

        self::assertTrue($this->policy()->stopIdle($state));
        $this->drain();

        self::assertSame(ChatRunEnd::StoppedByUser, $this->stored($state->runId)->end, 'a unit that comes late finds it ended');
    }

    public function testARunThatIsAtWorkIsLeftToItsUnit(): void
    {
        $this->model(new ScriptedChatRunModel());
        $state = $this->open();
        $this->store->runs()->requestCancel($state->runId);
        self::assertNotNull($this->store->runs()->claim($state->runId, 1, 60_000));

        self::assertFalse($this->policy()->stopIdle($state));
        self::assertFalse($this->stored($state->runId)->isTerminal());
    }

    public function testAnActionApprovedBeforeTheStopDoesNotStayApproved(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();
        $this->approve();
        $this->store->runs()->requestCancel($state->runId);

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::StoppedByUser, $stored->end);
        self::assertCount(1, $this->tools->runs, 'the approved action did not run');
        self::assertSame(Approval::STATUS_FAILED, $this->waitingApproval()->getStatus());
        self::assertSame('', ChatRunDelivery::text($stored), 'a stop by its person says nothing more');
    }

    public function testAnApprovedActionThatDidNotRunIsSaidWhenLongRunsWereSwitchedOff(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();
        $this->approve();
        $this->world->now = ChatRunEnd::LoopOff;

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::LoopOff, $stored->end);
        self::assertCount(1, $this->tools->runs, 'the approved action did not run');
        self::assertSame(Approval::STATUS_FAILED, $this->waitingApproval()->getStatus());
        self::assertSame(ChatRunEnd::LoopOff->sentence('de')."\n\n".ChatRunNotRun::sentence('de'), ChatRunDelivery::text($stored));
    }

    /** The approved call was refused after all, and the run went on to ask for the next one. */
    public function testAnEarlierApprovalOfTheRunIsClosedToo(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order'), ScriptedChatRunModel::says('Ordered.')));
        $state = $this->waitingRun();
        $refused = new Approval(self::USER_ID, ChatRunApprovals::requestedBy($state->runId), 'custom:order', 'write', time() + 3600);
        $refused->markApproved(self::USER_ID);
        $this->earlier = [$refused];
        $this->tools->played['custom:order'] = function (): ChatToolResult {
            $this->waitingApproval()->markExecuted('chat_run');

            return ChatToolResult::text('Ordered.');
        };
        $this->approve();

        $this->drain();

        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
        self::assertSame(Approval::STATUS_FAILED, $refused->getStatus());
        self::assertSame(Approval::STATUS_EXECUTED, $this->waitingApproval()->getStatus());
    }

    /** The worker died in the unit that runs the action: it may have run. */
    public function testAfterALostUnitNothingIsSaidAboutTheAction(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();
        $this->approve();
        $this->tools->played['custom:order'] = static fn (): never => throw new \LogicException('The worker died.');
        $this->drainFailing();
        $this->clock->modify('+'.(ChatRunUnitHandler::LEASE_MS / 1000 + 1).' seconds');
        self::assertSame(1, $this->reaper()->reap()['redispatched']);
        $this->world->now = ChatRunEnd::LoopOff;

        $this->drain();

        self::assertSame(ChatRunEnd::LoopOff->sentence('de'), ChatRunDelivery::text($this->stored($state->runId)));
    }

    /** The unit was lost after the action, before its checkpoint: the call still waits, but it ran. */
    public function testAnActionThatRanIsNeverSaidNotToHaveRun(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();
        $this->approve();
        $this->waitingApproval()->markExecuted('chat_run');
        $this->world->now = ChatRunEnd::LoopOff;

        $this->drain();

        self::assertSame(ChatRunEnd::LoopOff->sentence('de'), ChatRunDelivery::text($this->stored($state->runId)));
        self::assertSame(Approval::STATUS_EXECUTED, $this->waitingApproval()->getStatus());
    }

    public function testADeclinedActionIsNotNamedWhenLongRunsWereSwitchedOff(): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();
        $this->waitingApproval()->markRejected(self::USER_ID);
        $this->resume()->decided(FakeChatRunToolbox::APPROVAL_ID);
        $this->forwardMessages();
        $this->world->now = ChatRunEnd::LoopOff;

        $this->drain();

        self::assertSame(ChatRunEnd::LoopOff->sentence('de'), ChatRunDelivery::text($this->stored($state->runId)));
        self::assertSame(Approval::STATUS_REJECTED, $this->waitingApproval()->getStatus());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnApprovalGivenAsTheRunEndedDoesNotStayApproved(bool $checkpointLeft): void
    {
        $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::calls('custom:order')));
        $state = $this->waitingRun();
        $run = $checkpointLeft ? $state->runId : RunIds::newId($this->clock);
        if ($checkpointLeft) {
            $this->store->runs()->requestCancel($state->runId);
            self::assertTrue($this->policy()->stopIdle($state));
        }
        $this->approval = new Approval(self::USER_ID, ChatRunApprovals::requestedBy($run), 'custom:order', 'write', time() + 3600);
        $this->approval->markApproved(self::USER_ID);

        $this->resume()->decided(FakeChatRunToolbox::APPROVAL_ID);

        self::assertSame(Approval::STATUS_FAILED, $this->approval->getStatus());
        self::assertSame([], $this->messages);
    }

    /** The person approves the waiting action, and the next step of the run is queued. */
    private function approve(): void
    {
        $this->waitingApproval()->markApproved(self::USER_ID);
        $this->resume()->decided(FakeChatRunToolbox::APPROVAL_ID);
        $this->forwardMessages();
    }

    private function rejectNote(): ChatRunRejectNote
    {
        return new ChatRunRejectNote($this->rows(), $this->store);
    }

    private function waitingRun(): ChatRunState
    {
        $state = $this->open('Order paper.');
        $this->drain();
        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Waiting, $stored->status);
        $this->approval = new Approval(self::USER_ID, ChatRunApprovals::requestedBy($state->runId), 'custom:order', 'write', time() + 3600);
        (new \ReflectionProperty(Approval::class, 'id'))->setValue($this->approval, FakeChatRunToolbox::APPROVAL_ID);

        return $stored;
    }

    /**
     * How the step list shows the run's only tool call.
     *
     * @return array{declined: mixed, failed: mixed}
     */
    private function shownStep(string $runId): array
    {
        $steps = array_values(array_filter($this->events->replay($runId, 0), static fn (array $event): bool => ChatRunEvents::TOOL_RESULT === $event['event']));
        self::assertCount(1, $steps);

        return ['declined' => $steps[0]['data']['declined'] ?? null, 'failed' => $steps[0]['data']['failed'] ?? null];
    }

    private function waitingApproval(): Approval
    {
        if (null === $this->approval) {
            self::fail('waitingRun() did not create the approval card.');
        }

        return $this->approval;
    }

    private function drainFailing(): void
    {
        try {
            $this->drain();
        } catch (\LogicException) {
        }
    }

    private function forwardMessages(): void
    {
        foreach ($this->messages as $message) {
            $this->bus->dispatch($message->runId(), $message->unit(), $message->seq(), 0);
        }
        $this->messages = [];
    }

    private function reaper(): RunReaper
    {
        return new RunReaper($this->store->runs(), $this->policy(), $this->bus, $this->clock, new NullLogger(), ChatRunUnitHandler::LEASE_MS);
    }

    private function policy(): ChatRunReapPolicy
    {
        $repo = $this->rows();

        return new ChatRunReapPolicy($this->store, $repo, new ChatRunApprovals($repo, $this->clock, ApprovalArgsFactory::create()), $this->resume($repo), $this->step, $this->handler, $this->createStub(ChatRunMediaWake::class), $this->createStub(ChatRepository::class));
    }

    private function rows(): ApprovalRepository
    {
        $repo = $this->createStub(ApprovalRepository::class);
        $repo->method('find')->willReturnCallback(fn (): ?Approval => $this->approval);
        $repo->method('findOpenForRequestedBy')->willReturnCallback(fn (string $requestedBy): array => array_values(array_filter(
            [...$this->earlier, $this->approval],
            static fn (?Approval $approval): bool => true === $approval?->isOpen() && $approval->getRequestedBy() === $requestedBy,
        )));
        $repo->method('expireIfPending')->willReturnCallback(function (int $id): bool {
            $this->expired[] = $id;
            $this->approval?->markExpired();

            return true;
        });
        $repo->method('closeIfOpen')->willReturnCallback(function (Approval $approval, string $reason): bool {
            if ($approval->isPending()) {
                $this->expired[] = (int) $approval->getId();
                $approval->markExpired();
            } else {
                $approval->markFailed($reason);
            }

            return true;
        });

        return $repo;
    }

    private function resume(?ApprovalRepository $repo = null): ChatRunResume
    {
        if (null === $repo) {
            $repo = $this->rows();
        }
        $messenger = $this->createStub(MessageBusInterface::class);
        $messenger->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            if ($message instanceof RunChatUnit) {
                $this->messages[] = $message;
            }

            return new Envelope($message);
        });

        return new ChatRunResume($repo, new ChatRunApprovals($repo, $this->clock, ApprovalArgsFactory::create()), $this->store, $this->handler, new MessengerChatRunUnitBus($messenger), $this->events);
    }
}
