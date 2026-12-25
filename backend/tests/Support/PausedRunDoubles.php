<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Repository\AgentRepository;
use App\Repository\ApprovalRepository;
use App\Repository\MessageRepository;
use App\Repository\PromptRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;
use App\Service\Agent\AgentPinResolver;
use App\Service\Email\InternalEmailService;
use App\Service\Multitask\TaskPlanStore;
use App\Service\SavedTask\SavedTaskAgentPin;
use App\Service\SavedTask\SavedTaskPausedRun;
use App\Service\SavedTask\SavedTaskResultMail;
use App\Service\SavedTask\SavedTaskRunOutcome;
use App\Service\SavedTask\SavedTaskStepCards;
use App\Service\Tool\ApprovalRealtimeNotifier;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/** The real classes around a paused run, on the repositories of a unit test. */
trait PausedRunDoubles
{
    /** @var list<object> what was handed to the queue */
    private array $queued = [];

    private function pausedRunOn(SavedTaskRunRepository $runs, ApprovalRepository $approvals, TaskPlanStore $plans, ?LockFactory $locks = null): SavedTaskPausedRun
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->queued[] = $message;

            return new Envelope($message);
        });

        return new SavedTaskPausedRun($locks ?? new LockFactory(new InMemoryStore()), $runs, $plans, $approvals, $bus);
    }

    private function runOutcomeOn(SavedTaskRunRepository $runs, SavedTaskRepository $tasks, UserRepository $users, ApprovalRepository $approvals, TaskPlanStore $plans, ?InternalEmailService $mail = null, ?MessageRepository $messages = null, ?ApprovalRealtimeNotifier $realtime = null): SavedTaskRunOutcome
    {
        if ($runs instanceof Stub) {
            $runs->method('atOnce')->willReturnCallback(static fn (\Closure $change): mixed => $change());
        }

        return new SavedTaskRunOutcome(
            $runs,
            $tasks,
            $users,
            $approvals,
            $plans,
            $this->stepCardsOn($plans, $messages),
            new SavedTaskResultMail($mail ?? $this->createStub(InternalEmailService::class), new NullLogger(), ApprovalsTranslator::taskWording()),
            $realtime ?? $this->createStub(ApprovalRealtimeNotifier::class),
            ApprovalsTranslator::create(),
        );
    }

    /**
     * The agent pin of a continued run. Without a resolver the task has no
     * agent that answers, as for a task that names none.
     */
    private function agentPinOn(?AgentPinResolver $resolver = null): SavedTaskAgentPin
    {
        return new SavedTaskAgentPin(
            $resolver ?? $this->createStub(AgentPinResolver::class),
            $this->createStub(PromptRepository::class),
            $this->createStub(AgentRepository::class),
        );
    }

    private function stepCardsOn(TaskPlanStore $plans, ?MessageRepository $messages = null): SavedTaskStepCards
    {
        return new SavedTaskStepCards($plans, $messages ?? $this->createStub(MessageRepository::class), $this->createStub(EntityManagerInterface::class), new NullLogger());
    }
}
