<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Approval;
use App\Entity\Message;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\ChatRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;
use App\Service\Email\InternalEmailService;
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeContextRehydrator;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\TaskPlanStore;
use App\Service\RateLimitService;
use App\Service\SavedTask\Graph\SavedTaskPlanFactory;
use App\Service\SavedTask\Graph\StepInputResolver;
use App\Service\SavedTask\SavedTaskDelivery;
use App\Service\SavedTask\SavedTaskNotWaitingException;
use App\Service\SavedTask\SavedTaskResultMail;
use App\Service\SavedTask\SavedTaskResumeReply;
use App\Service\SavedTask\SavedTaskResumeService;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Resuming a paused run must only ever accept the approval that run paused for.
 */
final class SavedTaskResumeServiceTest extends TestCase
{
    private const RESULT = 'The weekly report.';

    /**
     * @return iterable<string, array{Approval, string}>
     */
    public static function mismatchedApprovals(): iterable
    {
        yield 'another owner' => [self::approval(ownerId: 77, requestedBy: 'task_run:8:n2', approved: true), 'n2'];
        yield 'still pending' => [self::approval(ownerId: 9, requestedBy: 'task_run:8:n2', approved: false), 'n2'];
        yield 'another run' => [self::approval(ownerId: 9, requestedBy: 'task_run:99:n2', approved: true), 'n2'];
        yield 'another step' => [self::approval(ownerId: 9, requestedBy: 'task_run:8:n2', approved: true), 'n3'];
        yield 'a chat approval' => [self::approval(ownerId: 9, requestedBy: 'chat:123', approved: true), 'n2'];
    }

    #[DataProvider('mismatchedApprovals')]
    public function testAnApprovalThatDoesNotBelongToThisRunAndStepIsRefused(Approval $approval, string $nodeId): void
    {
        $run = new SavedTaskRun(5, 'webhook');
        $run->markWaitingApproval('n2');
        (new \ReflectionProperty(SavedTaskRun::class, 'id'))->setValue($run, 8);
        $task = new SavedTask(9, 12, 'Paused');

        $runs = $this->createMock(SavedTaskRunRepository::class);
        $runs->method('find')->willReturn($run);
        $tasks = $this->createMock(SavedTaskRepository::class);
        $tasks->method('find')->willReturn($task);
        $users = $this->createMock(UserRepository::class);
        $users->method('find')->willReturn($this->createMock(User::class));
        $approvals = $this->createMock(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);

        $registry = $this->createMock(ToolRegistry::class);
        $registry->expects(self::never())->method('get');
        $executor = $this->createMock(DagExecutor::class);
        $executor->expects(self::never())->method('resume');

        $service = new SavedTaskResumeService(
            $runs,
            $tasks,
            $users,
            $approvals,
            $this->createStub(SavedTaskPlanFactory::class),
            $this->createStub(NodeContextRehydrator::class),
            $executor,
            $this->createStub(TaskPlanStore::class),
            $this->createStub(RateLimitService::class),
            $registry,
            new NullLogger(),
            $this->createStub(ApprovalPolicy::class),
            new StepInputResolver(),
            $this->createStub(SavedTaskResumeReply::class),
        );

        $this->expectException(SavedTaskNotWaitingException::class);

        $service->resume(8, $nodeId, 1);
    }

    public function testResumeForwardsTheSavedTaskNameIntoContextOptions(): void
    {
        [$run, $task, $approval] = self::waitingRun();
        $capturedOptions = null;

        $this->resumeService($run, $task, $approval, $this->createStub(SavedTaskResumeReply::class), null, $capturedOptions)->resume(8, 'n2', 1);

        self::assertSame('Weekly report', $capturedOptions['saved_task_name'] ?? null);
        self::assertSame(8, $capturedOptions['saved_task_run_id'] ?? null);
    }

    /**
     * @return iterable<string, array{string, ?\Throwable, int, string, ?string}>
     */
    public static function mailOutcomes(): iterable
    {
        yield 'email, the mail goes out' => [SavedTaskDelivery::EMAIL, null, 1, SavedTaskRun::STATUS_COMPLETED, null];
        yield 'email, the mail fails' => [SavedTaskDelivery::EMAIL, new \RuntimeException('Mail server down'), 1, SavedTaskRun::STATUS_FAILED, 'The result could not be emailed. It is saved in the task chat.'];
        yield 'chat, no mail' => [SavedTaskDelivery::CHAT, null, 0, SavedTaskRun::STATUS_COMPLETED, null];
    }

    /**
     * A task that chose email mails its result also when it finished after
     * an approval, and the run does not count as done when the mail failed.
     */
    #[DataProvider('mailOutcomes')]
    public function testAResumedRunMailsItsResultWhenTheTaskChoseEmail(string $delivery, ?\Throwable $mailError, int $mails, string $status, ?string $error): void
    {
        [$run, $task, $approval] = self::waitingRun();
        (new SavedTaskDelivery())->apply($task, $delivery);
        $owner = (new User())->setMail('ada@example.org');
        $owner->setEmailVerified(true);
        $mail = $this->createMock(InternalEmailService::class);
        $mail->method('withAutomaticAgentNotice')->willReturnArgument(0);
        $sent = $mail->expects(self::exactly($mails))
            ->method('sendTaskResultEmail')
            ->with('ada@example.org', 'Weekly report', self::RESULT);
        if (null !== $mailError) {
            $sent->willThrowException($mailError);
        }
        $reply = new SavedTaskResumeReply(
            $this->createStub(ChatRepository::class),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            new SavedTaskResultMail($mail, new NullLogger()),
        );

        $this->resumeService($run, $task, $approval, $reply, $owner)->resume(8, 'n2', 1);

        self::assertSame($status, $run->getStatus());
        self::assertSame($error, $run->getError());
    }

    /**
     * Run 8 of the task "Weekly report" waits at step n2, and its owner
     * approved that step.
     *
     * @return array{SavedTaskRun, SavedTask, Approval}
     */
    private static function waitingRun(): array
    {
        $run = new SavedTaskRun(5, 'webhook');
        $run->markWaitingApproval('n2', null, [SavedTaskPlanFactory::RUN_PLAN => TaskPlan::singleChatPlan()->toArray()]);
        (new \ReflectionProperty(SavedTaskRun::class, 'id'))->setValue($run, 8);

        return [$run, new SavedTask(9, 12, 'Weekly report'), self::approval(ownerId: 9, requestedBy: 'task_run:8:n2', approved: true)];
    }

    /**
     * @param array<string, mixed>|null $capturedOptions receives the options the resumed steps run with
     */
    private function resumeService(SavedTaskRun $run, SavedTask $task, Approval $approval, SavedTaskResumeReply $reply, ?User $owner = null, ?array &$capturedOptions = null): SavedTaskResumeService
    {
        $runs = $this->createMock(SavedTaskRunRepository::class);
        $runs->method('find')->willReturn($run);
        $runs->expects(self::once())->method('save');
        $tasks = $this->createMock(SavedTaskRepository::class);
        $tasks->method('find')->willReturn($task);
        $tasks->expects(self::once())->method('save');
        $users = $this->createMock(UserRepository::class);
        $users->method('find')->willReturn($owner ?? $this->createMock(User::class));
        $approvals = $this->createMock(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);
        $approvals->expects(self::once())->method('save');

        $rateLimits = $this->createMock(RateLimitService::class);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);

        $registry = $this->createMock(ToolRegistry::class);
        $registry->method('get')->willReturn($this->createStub(ToolDescriptor::class));

        $planFactory = $this->createMock(SavedTaskPlanFactory::class);
        // The run goes on with the plan it paused in, not one built afresh.
        $planFactory->expects(self::once())
            ->method('forRun')
            ->with(self::identicalTo($task), self::identicalTo($run->getPlanSnapshot()))
            ->willReturn(TaskPlan::singleChatPlan());

        $rehydrator = $this->createMock(NodeContextRehydrator::class);
        $rehydrator->expects(self::once())
            ->method('fromRun')
            ->willReturnCallback(function (SavedTaskRun $resumed, array $options) use (&$capturedOptions): NodeContext {
                $capturedOptions = $options;

                return new NodeContext($this->createStub(Message::class), [], 9, [], $options);
            });

        $executor = $this->createMock(DagExecutor::class);
        $executor->expects(self::once())
            ->method('resume')
            ->willReturn([
                'content' => self::RESULT,
                'node_statuses' => ['n2' => 'done'],
                'all_failed' => false,
            ]);

        return new SavedTaskResumeService(
            $runs,
            $tasks,
            $users,
            $approvals,
            $planFactory,
            $rehydrator,
            $executor,
            $this->createStub(TaskPlanStore::class),
            $rateLimits,
            $registry,
            new NullLogger(),
            $this->createStub(ApprovalPolicy::class),
            new StepInputResolver(),
            $reply,
        );
    }

    private static function approval(int $ownerId, string $requestedBy, bool $approved): Approval
    {
        $approval = new Approval($ownerId, $requestedBy, 'custom:crm', 'write', time() + 3600);
        if ($approved) {
            $approval->markApproved($ownerId);
        }

        return $approval;
    }
}
