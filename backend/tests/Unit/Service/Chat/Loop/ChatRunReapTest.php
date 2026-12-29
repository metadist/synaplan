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
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunResume;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStatus;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Chat\Loop\ChatRunUnitHandler;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Chat\Loop\MessengerChatRunUnitBus;
use App\Service\Run\RunIds;
use App\Service\Run\RunReaper;
use App\Service\Run\RunStoreUnavailable;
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

    /** The worker died after it took the unit: nothing had run yet. */
    public function testAWorkerLostBeforeAnActionLeavesItToTheNext(): void
    {
        $model = $this->acting('send_mail');
        $state = $this->open();
        $this->drain(1);
        $next = array_shift($this->bus->queued);
        self::assertNotNull($next);
        self::assertNotNull($this->store->runs()->claim($state->runId, $next['seq'], ChatRunUnitHandler::LEASE_MS));

        $this->takeOver();

        self::assertSame(['send_mail'], $this->ran());
        self::assertSame(['send_mail' => 'send_mail is done.'], $this->told($model));
    }

    public function testAnActionItsWorkerWasLostInIsNotRepeated(): void
    {
        $model = $this->acting('send_mail');
        $this->tools->played['send_mail'] = static fn (): never => throw new \LogicException('The worker died.');
        $state = $this->open();
        $this->drainFailing();

        $this->takeOver();

        self::assertSame(['send_mail'], $this->ran());
        self::assertSame(['send_mail' => ChatToolResult::UNKNOWN], $this->told($model));
        self::assertSame(['declined' => false, 'failed' => true], $this->shownStep($state->runId));
        self::assertNull($this->stored($state->runId)->began);
    }

    /** The long model call after the action is where a worker is lost most often. */
    public function testAWorkerLostInTheModelCallKeepsWhatItsActionsDid(): void
    {
        $this->model(new ScriptedChatRunModel(self::step('create_video', 'send_mail')));
        $film = ['job' => 'job1', 'kind' => 'video', 'label' => 'a sailing boat', 'file' => 41, 'told' => true];
        $this->tools->played['create_video'] = static function (ChatRunState $state) use ($film): ChatToolResult {
            $state->media[] = $film;

            return ChatToolResult::text('Started as m1.');
        };
        $this->tools->results['send_mail'] = 'Sent to Ada.';
        $state = $this->open();
        $this->drainFailing();

        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::says('The mail is out.')));
        $this->takeOver();

        self::assertSame(['create_video', 'send_mail'], $this->ran());
        self::assertSame(['create_video' => 'Started as m1.', 'send_mail' => 'Sent to Ada.'], $this->told($model, 0));
        self::assertSame([$film], $this->stored($state->runId)->media, 'what an action changed in the run is kept with it');
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    public function testOfThreeActionsOnlyTheOneTheWorkerWasLostInIsUnknown(): void
    {
        $model = $this->acting('send_mail', 'create_event', 'share_file');
        $this->tools->played['create_event'] = static fn (): never => throw new \LogicException('The worker died.');
        $this->open();
        $this->drainFailing();

        $this->takeOver();

        self::assertSame(['send_mail', 'create_event', 'share_file'], $this->ran());
        self::assertSame(['send_mail' => 'send_mail is done.', 'create_event' => ChatToolResult::UNKNOWN, 'share_file' => 'share_file is done.'], $this->told($model));
    }

    /** Redis wrote it, but its answer came too late: the worker cannot know, so it does not act. */
    public function testAnActionThatIsNotKnownToBeStoredAsBegunDoesNotRun(): void
    {
        $model = $this->acting('web_search', 'send_mail');
        $this->tools->played['web_search'] = function (): ChatToolResult {
            $this->keys->losesAnswerOf = 'set';
            $this->keys->lostAnswers = 2;

            return ChatToolResult::text('Found.');
        };
        $this->open();
        $this->drainFailing();
        self::assertSame(['web_search'], $this->ran());

        $this->takeOver();

        self::assertSame(['web_search'], $this->ran());
        self::assertSame(['web_search' => 'Found.', 'send_mail' => ChatToolResult::UNKNOWN], $this->told($model));
    }

    /** Before the action and after it: a store that answers late once costs neither the action nor its result. */
    #[TestWith(['web_search'])]
    #[TestWith(['send_mail'])]
    public function testOneLateAnswerOfTheStoreCostsNothing(string $during): void
    {
        $model = $this->acting('web_search', 'send_mail');
        $this->tools->played[$during] = function () use ($during): ChatToolResult {
            $this->keys->losesAnswerOf = 'set';

            return ChatToolResult::text($during.' is done.');
        };
        $state = $this->open();

        $this->drain();

        self::assertSame(['web_search', 'send_mail'], $this->ran());
        self::assertSame(['web_search' => 'web_search is done.', 'send_mail' => 'send_mail is done.'], $this->told($model));
        self::assertSame(ChatRunEnd::Answered, $this->stored($state->runId)->end);
    }

    /** The worker had only asked for the approval: nothing ran, and the card the person sees still counts, also when they answered it meanwhile. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAWorkerLostAfterItAskedForAnApprovalLeavesTheCardInPlace(bool $answeredMeanwhile): void
    {
        $model = $this->acting('custom:order');
        $state = $this->lostAfterAsking();
        if ($answeredMeanwhile) {
            $this->waitingApproval()->markApproved(self::USER_ID);
            $this->resume()->decided(FakeChatRunToolbox::APPROVAL_ID);
        }

        $this->takeOver();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunStatus::Waiting, $stored->status);
        self::assertSame(FakeChatRunToolbox::APPROVAL_ID, $stored->awaitedApproval());
        self::assertSame(['custom:order'], $this->ran(), 'nobody is asked twice');

        $answeredMeanwhile || $this->waitingApproval()->markApproved(self::USER_ID);
        self::assertSame(1, $this->reaper()->reap()['waited']);
        $this->forwardMessages();
        $this->drain();

        self::assertSame([null, FakeChatRunToolbox::APPROVAL_ID], array_column($this->tools->runs, 'approvalId'), 'it runs once, with its approval');
        self::assertSame(['custom:order' => 'custom:order is done.'], $this->told($model));
    }

    public function testAStopAfterTheWorkerOnlyAskedNamesNothingAsUnknown(): void
    {
        $this->acting('custom:order');
        $state = $this->lostAfterAsking();
        $this->store->runs()->requestCancel($state->runId);

        $this->takeOver();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::StoppedByUser, $stored->end);
        self::assertNull($stored->began);
        self::assertNotContains(ChatRunEvents::TOOL_RESULT, $this->eventNames($state->runId));
    }

    /** One worker is lost in the first action, the next one in the second: the run ends there. */
    public function testARunThatEndsOnAnUnknownActionSaysSoInItsSteps(): void
    {
        $this->acting('send_mail', 'create_event');
        $dies = static fn (): never => throw new \LogicException('The worker died.');
        $this->tools->played = ['send_mail' => $dies, 'create_event' => $dies];
        $state = $this->open();
        $this->drainFailing();
        $this->clock->modify('+'.(ChatRunUnitHandler::LEASE_MS / 1000 + 1).' seconds');
        self::assertSame(1, $this->reaper()->reap()['redispatched']);
        $this->drainFailing();
        $this->clock->modify('+'.(ChatRunUnitHandler::LEASE_MS / 1000 + 1).' seconds');
        self::assertSame(1, $this->reaper()->reap()['interrupted']);

        $steps = array_values(array_filter($this->events->replay($state->runId, 0), static fn (array $event): bool => ChatRunEvents::TOOL_RESULT === $event['event']));

        self::assertSame(ChatRunEnd::WorkerLost, $this->stored($state->runId)->end);
        self::assertSame(['send_mail' => true, 'create_event' => true], array_column(array_column($steps, 'data'), 'unknown', 'tool'));
        self::assertCount(2, $steps);
    }

    /** Reading a folder is no action, but the files it brought in are in the chat: a second fetch would add them again. */
    public function testWhatAFetchBroughtInIsKeptWhenTheWorkerIsLostInTheModelCall(): void
    {
        $this->tools->results['fetch_from_folder'] = 'Two files.';
        $this->model(new ScriptedChatRunModel(self::step('fetch_from_folder')));
        $this->open();
        $this->drainFailing();

        $model = $this->model(new ScriptedChatRunModel(ScriptedChatRunModel::says('Two files came in.')));
        $this->takeOver();

        self::assertSame(['fetch_from_folder'], $this->ran());
        self::assertSame(['fetch_from_folder' => 'Two files.'], $this->told($model, 0));
    }

    public function testAnActionWhoseResultCouldNotBeStoredIsNotRepeated(): void
    {
        $model = $this->acting('send_mail');
        $this->tools->played['send_mail'] = function (): ChatToolResult {
            $this->keys->away = true;

            return ChatToolResult::text('Sent to Ada.');
        };
        $this->open();
        $this->drainFailing();

        $this->keys->away = false;
        $this->takeOver();

        self::assertSame(['send_mail'], $this->ran());
        self::assertSame(['send_mail' => ChatToolResult::UNKNOWN], $this->told($model));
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

    /** The approval card is open, but the worker died before it could store that the run waits for it. */
    private function lostAfterAsking(): ChatRunState
    {
        $this->tools->played['custom:order'] = static fn (): never => throw new \LogicException('The worker died.');
        $state = $this->open();
        $this->drainFailing();
        unset($this->tools->played['custom:order']);
        $this->tools->asked = FakeChatRunToolbox::APPROVAL_ID;
        $this->approval = $this->card($state->runId);

        return $state;
    }

    private function card(string $runId): Approval
    {
        $card = new Approval(self::USER_ID, ChatRunApprovals::requestedBy($runId), 'custom:order', 'write', time() + 3600);
        (new \ReflectionProperty(Approval::class, 'id'))->setValue($card, FakeChatRunToolbox::APPROVAL_ID);

        return $card;
    }

    /** A model that asks for these actions in one step and then answers. */
    private function acting(string ...$names): ScriptedChatRunModel
    {
        foreach ($names as $name) {
            $this->tools->results[$name] = $name.' is done.';
        }

        return $this->model(new ScriptedChatRunModel(self::step(...$names), ScriptedChatRunModel::says('Done.')));
    }

    private static function step(string ...$names): ChatRunReply
    {
        return new ChatRunReply('', array_map(static fn (string $name): array => ['id' => 'call_'.$name, 'name' => $name, 'args' => []], array_values($names)), 1_000);
    }

    /** The lease of the lost worker runs out, and another one takes the unit. */
    private function takeOver(): void
    {
        $this->clock->modify('+'.(ChatRunUnitHandler::LEASE_MS / 1000 + 1).' seconds');
        self::assertSame(1, $this->reaper()->reap()['redispatched']);
        $this->drain();
    }

    /** @return list<string> every call that ran, in order */
    private function ran(): array
    {
        return array_column($this->tools->runs, 'name');
    }

    /** @return array<string, string> what the model read about each call of the last step, by the tool's name */
    private function told(ScriptedChatRunModel $model, int $call = 1): array
    {
        $results = array_values(array_filter($model->calls[$call]['messages'], static fn (array $message): bool => 'tool' === $message['role']));
        self::assertSame(array_unique(array_column($results, 'tool_call_id')), array_column($results, 'tool_call_id'), 'a call has one result');

        return array_column($results, 'content', 'name');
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
        self::assertSame(FakeChatRunToolbox::APPROVAL_ID, $stored->lastApproval);
        $this->approval = $this->card($state->runId);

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
        } catch (\LogicException|RunStoreUnavailable) {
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
