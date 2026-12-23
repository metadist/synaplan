<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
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
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Tests\Support\ToolGateDoubles;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Resuming a paused run must only ever accept the approval that run paused for.
 */
final class SavedTaskResumeServiceTest extends TestCase
{
    use ToolGateDoubles;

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
        $owner = $this->verifiedOwner();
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
            $this->openToolGate(),
            $this->createStub(MessageRepository::class),
        );

        $this->resumeService($run, $task, $approval, $reply, $owner)->resume(8, 'n2', 1);

        self::assertSame($status, $run->getStatus());
        self::assertSame($error, $run->getError());
    }

    /**
     * @return iterable<string, array{string, ?\Throwable, string, string}>
     */
    public static function endingsAfterAnApproval(): iterable
    {
        yield 'completed' => [SavedTaskDelivery::CHAT, null, 'done', SavedTaskRun::STATUS_COMPLETED];
        yield 'every step failed' => [SavedTaskDelivery::CHAT, null, 'failed', SavedTaskRun::STATUS_FAILED];
        yield 'the mail fails and says the result is in the chat' => [SavedTaskDelivery::EMAIL, new \RuntimeException('Mail server down'), 'done', SavedTaskRun::STATUS_FAILED];
    }

    /**
     * The chat asked for the approval, so it also shows what came of it.
     */
    #[DataProvider('endingsAfterAnApproval')]
    public function testAResumedRunPostsItsTextToTheChatOfTheTaskOnce(string $delivery, ?\Throwable $mailError, string $step, string $status): void
    {
        [$run, $task, $approval] = self::waitingRun();
        (new SavedTaskDelivery())->apply($task, $delivery);
        $task->setChatId(31);
        $chat = (new Chat())->setUserId(9);
        $posted = [];
        $order = [];
        $onSave = static function () use (&$order): void {
            $order[] = 'approval saved';
        };
        $onPost = static function () use (&$order): void {
            $order[] = 'posted';
        };

        $this->resumeService($run, $task, $approval, $this->chatReply($chat, $posted, $mailError, $onPost), $this->verifiedOwner(), step: $step, onSave: $onSave)->resume(8, 'n2', 1);

        self::assertSame($status, $run->getStatus());
        // A flush that fails closes the entity manager: nothing may be left to save after it.
        self::assertSame(['approval saved', 'posted'], $order);
        self::assertCount(1, $posted);
        self::assertSame(self::RESULT, $posted[0]->getText());
        self::assertSame('OUT', $posted[0]->getDirection());
        self::assertSame($chat, $posted[0]->getChat());
    }

    public function testAChatThatCannotBeWrittenLeavesTheRunCompleted(): void
    {
        [$run, $task, $approval] = self::waitingRun();
        $task->setChatId(31);
        $posted = [];
        $broken = static fn () => throw new \RuntimeException('The database went away');

        $this->resumeService($run, $task, $approval, $this->chatReply((new Chat())->setUserId(9), $posted, onPost: $broken), $this->verifiedOwner())->resume(8, 'n2', 1);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus());
        self::assertSame(Approval::STATUS_EXECUTED, $approval->getStatus());
    }

    public function testARunThatPausesAgainPostsNothingYet(): void
    {
        [$run, $task, $approval] = self::waitingRun();
        $task->setChatId(31);
        $posted = [];

        $this->resumeService($run, $task, $approval, $this->chatReply((new Chat())->setUserId(9), $posted), $this->verifiedOwner(), step: 'waiting_approval')->resume(8, 'n2', 1);

        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $run->getStatus());
        self::assertSame([], $posted);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function repliesOfThePause(): iterable
    {
        yield 'the waiting sentence' => ['Waiting for your approval. Nothing has been sent yet.', self::RESULT, 1];
        yield 'the draft the approved step sent' => [self::RESULT, self::RESULT, 0];
        yield 'a media token without its file' => ['Waiting for your approval. Nothing has been sent yet.', '__IMAGE_GENERATED__', 0];
    }

    #[DataProvider('repliesOfThePause')]
    public function testOnlyTextTheChatDoesNotShowYetIsPosted(string $shown, string $result, int $posts): void
    {
        [$run, $task, $approval] = self::waitingRun(messageId: 70);
        $task->setChatId(31);
        $chat = (new Chat())->setUserId(9);
        $posted = [];
        $question = (new Message())->setTrackingId(5)->setChat($chat)->setDirection('IN')->setText('Weekly report, please');
        $reply = (new Message())->setTrackingId(5)->setChat($chat)->setDirection('OUT')->setText($shown);
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnCallback(static fn (int $id): ?Message => 70 === $id ? $question : null);
        $messages->method('findByTrackingId')->willReturnCallback(static fn (int $id): array => 5 === $id ? [$question, $reply] : []);

        $this->resumeService($run, $task, $approval, $this->chatReply($chat, $posted, messages: $messages), $this->verifiedOwner(), result: $result)->resume(8, 'n2', 1);

        self::assertCount($posts, $posted);
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus());
    }

    public function testATaskWithoutAChatPostsNothingAndStillCompletes(): void
    {
        [$run, $task, $approval] = self::waitingRun();
        $posted = [];

        $this->resumeService($run, $task, $approval, $this->chatReply(null, $posted), $this->verifiedOwner())->resume(8, 'n2', 1);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus());
        self::assertSame([], $posted);
    }

    /**
     * @param list<Message> $posted receives every message the reply stores
     *
     * @param-out list<Message> $posted
     */
    private function chatReply(?Chat $chat, array &$posted, ?\Throwable $mailError = null, ?\Closure $onPost = null, ?MessageRepository $messages = null): SavedTaskResumeReply
    {
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturnCallback(static fn (int $id): ?Chat => 31 === $id ? $chat : null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$posted, $onPost): void {
            \assert($entity instanceof Message);
            null === $onPost || $onPost();
            $posted[] = $entity;
        });
        $mail = $this->createStub(InternalEmailService::class);
        $mail->method('withAutomaticAgentNotice')->willReturnArgument(0);
        if (null !== $mailError) {
            $mail->method('sendTaskResultEmail')->willThrowException($mailError);
        }

        return new SavedTaskResumeReply($chats, $em, new NullLogger(), new SavedTaskResultMail($mail, new NullLogger()), $this->openToolGate(), $messages ?? $this->createStub(MessageRepository::class));
    }

    private function verifiedOwner(): User
    {
        $owner = (new User())->setMail('ada@example.org');
        $owner->setEmailVerified(true);

        return $owner;
    }

    /**
     * What the owner approved, the step it was for, what the policy says now
     * and the sentence the run and the approval keep.
     *
     * @return iterable<string, array{string, string, array<string, mixed>, PolicyOutcome, string, string}>
     */
    public static function refusedResumes(): iterable
    {
        $mismatch = ['This approval no longer matches the step.', 'Diese Freigabe passt nicht mehr zu dem Schritt.'];

        yield 'another skill' => ['skill:email_me', 'save_to_folder', [], PolicyOutcome::Auto, ...$mismatch];
        yield 'another tool' => ['custom:crm', 'tool_call', ['tool' => 'custom:erp'], PolicyOutcome::Auto, ...$mismatch];
        yield 'other arguments' => ['custom:crm', 'tool_call', ['tool' => 'custom:crm', 'inputs' => ['id' => 2]], PolicyOutcome::Auto, ...$mismatch];
        yield 'blocked since' => ['custom:crm', 'tool_call', ['tool' => 'custom:crm'], PolicyOutcome::Block, 'I cannot do that. An administrator has turned this off.', 'Das kann ich nicht tun. Ein Administrator hat das ausgeschaltet.'];
        yield 'step set to block since' => ['custom:crm', 'tool_call', ['tool' => 'custom:crm', 'approval' => 'block'], PolicyOutcome::Block, 'I cannot do that. This step is set to never run this tool.', 'Das kann ich nicht tun. Dieser Schritt ist so eingestellt, dass er dieses Tool nie ausführt.'];
        yield 'every step failed' => ['custom:crm', 'tool_call', ['tool' => 'custom:crm'], PolicyOutcome::Auto, 'A step failed after approval', 'Ein Schritt ist nach der Freigabe fehlgeschlagen'];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('refusedResumes')]
    public function testAStepThatDoesNotRunAfterItsApprovalSaysWhyInTheAccountLanguage(string $approvedTool, string $capability, array $params, PolicyOutcome $policy, string $english, string $german): void
    {
        foreach (['en' => $english, 'de' => $german] as $locale => $sentence) {
            $plan = TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => 'n2', 'tasks' => [
                ['id' => 'n1', 'capability' => 'chat', 'depends_on' => [], 'inputs' => [], 'params' => []],
                ['id' => 'n2', 'capability' => $capability, 'depends_on' => ['n1'], 'inputs' => [], 'params' => $params],
            ]]);
            [$run, $task] = self::waitingRun();
            $approval = self::approval(ownerId: 9, requestedBy: 'task_run:8:n2', approved: true, tool: $approvedTool);

            $this->refusingService($run, $task, $approval, $plan, $policy, $locale)->resume(8, 'n2', 1);

            self::assertSame(SavedTaskRun::STATUS_FAILED, $run->getStatus());
            self::assertSame($sentence, $run->getError());
            self::assertSame($sentence, $approval->getResultRef());
        }
    }

    private function refusingService(SavedTaskRun $run, SavedTask $task, Approval $approval, TaskPlan $plan, PolicyOutcome $policy, string $locale): SavedTaskResumeService
    {
        $runs = $this->createStub(SavedTaskRunRepository::class);
        $runs->method('find')->willReturn($run);
        $tasks = $this->createStub(SavedTaskRepository::class);
        $tasks->method('find')->willReturn($task);
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);
        $planFactory = $this->createStub(SavedTaskPlanFactory::class);
        $planFactory->method('forRun')->willReturn($plan);
        $rehydrator = $this->createStub(NodeContextRehydrator::class);
        $rehydrator->method('fromRun')->willReturn(new NodeContext($this->createStub(Message::class), [], 9, [], []));
        $executor = $this->createStub(DagExecutor::class);
        $executor->method('resume')->willReturn(['content' => '', 'node_statuses' => ['n2' => 'failed'], 'all_failed' => true]);
        $rateLimits = $this->createStub(RateLimitService::class);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn($this->createStub(ToolDescriptor::class));
        $approvalPolicy = $this->createStub(ApprovalPolicy::class);
        $approvalPolicy->method('decide')->willReturn($policy);

        return new SavedTaskResumeService(
            $runs,
            $tasks,
            $this->accountsSpeaking($locale, 9),
            $approvals,
            $planFactory,
            $rehydrator,
            $executor,
            $this->createStub(TaskPlanStore::class),
            $rateLimits,
            $registry,
            new NullLogger(),
            $approvalPolicy,
            new StepInputResolver(),
            new SavedTaskResumeReply(
                $this->createStub(ChatRepository::class),
                $this->createStub(EntityManagerInterface::class),
                new NullLogger(),
                $this->createStub(SavedTaskResultMail::class),
                $this->openToolGate(),
                $this->createStub(MessageRepository::class),
            ),
        );
    }

    /**
     * Run 8 of the task "Weekly report" waits at step n2, and its owner
     * approved that step.
     *
     * @return array{SavedTaskRun, SavedTask, Approval}
     */
    private static function waitingRun(?int $messageId = null): array
    {
        $run = new SavedTaskRun(5, 'webhook');
        $run->markWaitingApproval('n2', $messageId, [SavedTaskPlanFactory::RUN_PLAN => TaskPlan::singleChatPlan()->toArray()]);
        (new \ReflectionProperty(SavedTaskRun::class, 'id'))->setValue($run, 8);

        return [$run, new SavedTask(9, 12, 'Weekly report'), self::approval(ownerId: 9, requestedBy: 'task_run:8:n2', approved: true)];
    }

    /**
     * @param array<string, mixed>|null $capturedOptions receives the options the resumed steps run with
     * @param string                    $step            how step n2 ends: done, failed or waiting_approval
     */
    private function resumeService(SavedTaskRun $run, SavedTask $task, Approval $approval, SavedTaskResumeReply $reply, ?User $owner = null, ?array &$capturedOptions = null, string $step = 'done', string $result = self::RESULT, ?\Closure $onSave = null): SavedTaskResumeService
    {
        $runs = $this->createMock(SavedTaskRunRepository::class);
        $runs->method('find')->willReturn($run);
        $runs->expects(self::once())->method('save');
        $tasks = $this->createMock(SavedTaskRepository::class);
        $tasks->method('find')->willReturn($task);
        $ended = 'waiting_approval' === $step ? self::never() : self::once();
        $tasks->expects($ended)->method('save');
        $users = $this->createMock(UserRepository::class);
        $users->method('find')->willReturn($owner ?? $this->createMock(User::class));
        $approvals = $this->createMock(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);
        $approvals->expects(clone $ended)->method('save')->willReturnCallback(static fn () => null === $onSave ? null : $onSave());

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
                'content' => $result,
                'node_statuses' => ['n2' => $step],
                'all_failed' => 'failed' === $step,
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

    private static function approval(int $ownerId, string $requestedBy, bool $approved, string $tool = 'custom:crm'): Approval
    {
        $approval = new Approval($ownerId, $requestedBy, $tool, 'write', time() + 3600);
        if ($approved) {
            $approval->markApproved($ownerId);
        }

        return $approval;
    }
}
