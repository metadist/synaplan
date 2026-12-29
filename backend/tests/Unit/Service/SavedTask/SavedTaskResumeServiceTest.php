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
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;
use App\Service\Agent\AgentPinResolver;
use App\Service\Agent\Exception\AgentNotAccessibleException;
use App\Service\Agent\Exception\AgentPausedException;
use App\Service\Email\InternalEmailService;
use App\Service\Media\GeneratedFileRegistrar;
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeContextRehydrator;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\ReplyLanguage;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\TaskPlanStore;
use App\Service\RateLimitService;
use App\Service\SavedTask\ApprovedStepCheck;
use App\Service\SavedTask\Graph\SavedTaskPlanFactory;
use App\Service\SavedTask\Graph\StepInputResolver;
use App\Service\SavedTask\SavedTaskContinuation;
use App\Service\SavedTask\SavedTaskDelivery;
use App\Service\SavedTask\SavedTaskNotWaitingException;
use App\Service\SavedTask\SavedTaskReplyFiles;
use App\Service\SavedTask\SavedTaskResultMail;
use App\Service\SavedTask\SavedTaskResumeReply;
use App\Service\SavedTask\SavedTaskResumeService;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Tests\Support\ApprovalArgsFactory;
use App\Tests\Support\ApprovalsTranslator;
use App\Tests\Support\PausedRunDoubles;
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
    use PausedRunDoubles;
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
            new SavedTaskContinuation($this->createStub(NodeContextRehydrator::class), $executor, $store = $this->createStub(TaskPlanStore::class), $this->agentPinOn()),
            $this->createStub(RateLimitService::class),
            new NullLogger(),
            new ApprovedStepCheck($registry, $this->createStub(ApprovalPolicy::class), new StepInputResolver(), $reply = $this->createStub(SavedTaskResumeReply::class), ApprovalArgsFactory::create()),
            $reply,
            $this->pausedRunOn($runs, $approvals, $store),
            $this->runOutcomeOn($runs, $tasks, $users, $approvals, $store),
            $this->stepCardsOn($store),
        );

        $this->expectException(SavedTaskNotWaitingException::class);

        $service->resume(8, $nodeId, 1);
    }

    /**
     * The steps after an approval follow the rules of an unattended run, as
     * the steps before the pause did.
     */
    public function testTheStepsAfterAnApprovalRunWithTheOptionsOfASavedTask(): void
    {
        [$run, $task, $approval] = self::waitingRun();
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, 5);
        $event = ['subject' => 'New lead'];
        $run->markWaitingApproval('n2', null, [...(array) $run->getPlanSnapshot(), 'trigger_payload' => $event]);
        $capturedOptions = null;

        $this->resumeService($run, $task, $approval, $this->createStub(SavedTaskResumeReply::class), null, $capturedOptions)->resume(8, 'n2', 1);

        self::assertSame([
            'saved_task' => true,
            'saved_task_id' => 5,
            'saved_task_run_id' => 8,
            'allow_unattended' => $task->allowsUnattended(),
            'saved_task_name' => 'Weekly report',
            'trigger_payload' => $event,
        ], $capturedOptions);
    }

    /** What the run writes after the pause stays in the owner's account language, as before it. */
    public function testTheStepsAfterAnApprovalKeepTheAccountLanguageOfTheOwner(): void
    {
        [$run, $task, $approval] = self::waitingRun();
        $owner = $this->verifiedOwner();
        $owner->setUserDetails(['language' => 'de']);
        $capturedOptions = null;

        $this->resumeService($run, $task, $approval, $this->createStub(SavedTaskResumeReply::class), $owner, $capturedOptions)->resume(8, 'n2', 1);

        self::assertSame('de', $capturedOptions[ReplyLanguage::ACCOUNT_OPTION] ?? null);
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
            new SavedTaskResultMail($mail, new NullLogger(), ApprovalsTranslator::taskWording()),
            $this->openToolGate(),
            $this->createStub(MessageRepository::class),
            $this->createStub(SavedTaskReplyFiles::class),
            ApprovalsTranslator::taskWording(),
        );

        $this->resumeService($run, $task, $approval, $reply, $owner)->resume(8, 'n2', 1);

        self::assertSame($status, $run->getStatus());
        self::assertSame($error, $run->getError());
    }

    /**
     * @return iterable<string, array{string, ?\Throwable, string, string, string}>
     */
    public static function endingsAfterAnApproval(): iterable
    {
        yield 'completed' => [SavedTaskDelivery::CHAT, null, 'done', SavedTaskRun::STATUS_COMPLETED, self::RESULT];
        yield 'every step failed' => [SavedTaskDelivery::CHAT, null, 'failed', SavedTaskRun::STATUS_FAILED, 'A step failed after approval.'];
        yield 'the mail fails and says the result is in the chat' => [SavedTaskDelivery::EMAIL, new \RuntimeException('Mail server down'), 'done', SavedTaskRun::STATUS_FAILED, self::RESULT];
    }

    /**
     * The chat asked for the approval, so it also shows what came of it.
     */
    #[DataProvider('endingsAfterAnApproval')]
    public function testAResumedRunPostsItsTextToTheChatOfTheTaskOnce(string $delivery, ?\Throwable $mailError, string $step, string $status, string $text): void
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
        self::assertSame($text, $posted[0]->getText());
        self::assertSame('OUT', $posted[0]->getDirection());
        self::assertSame($chat, $posted[0]->getChat());
    }

    /**
     * An earlier step delivered a text, then the approved step failed. The
     * action the owner approved did not happen, so nothing may read as done.
     */
    #[DataProvider('statusesNextToTheFailedStep')]
    public function testAFailedApprovedStepFailsTheRunAndTheChatSaysWhy(string $otherStep): void
    {
        [$run, $task, $approval] = self::waitingRun(messageId: 70);
        (new SavedTaskDelivery())->apply($task, SavedTaskDelivery::EMAIL);
        $task->setChatId(31);
        $chat = (new Chat())->setUserId(9);
        $posted = [];
        $error = 'Das andere System hat die Anfrage von „CRM“ nicht angenommen.';
        $noMail = new \LogicException('A run whose approved step failed mails no result');
        $owner = $this->verifiedOwner();
        $owner->setUserDetails(['language' => 'de']);

        $this->resumeService(
            $run,
            $task,
            $approval,
            $this->chatReply($chat, $posted, $noMail, messages: $this->conversation($chat, self::RESULT)),
            $owner,
            step: 'failed',
            result: self::RESULT."\n\n".$error,
            otherSteps: ['n1' => $otherStep],
            stepError: $error,
        )->resume(8, 'n2', 1);

        $sentence = 'Der freigegebene Schritt wurde nicht abgeschlossen: '.$error;
        self::assertSame([SavedTaskRun::STATUS_FAILED, $sentence, null], [$run->getStatus(), $run->getError(), $run->getWaitingNode()]);
        self::assertSame([Approval::STATUS_FAILED, $sentence], [$approval->getStatus(), $approval->getResultRef()]);
        self::assertSame(1, $task->getConsecutiveFailures());
        self::assertSame([$sentence], array_map(static fn (Message $message): string => $message->getText(), $posted));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function statusesNextToTheFailedStep(): iterable
    {
        yield 'the other step is done' => ['done'];
        yield 'the other step still waits' => ['waiting_approval'];
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function reasonsOfAFailedStep(): iterable
    {
        $start = 'The approved step was not completed: ';

        yield 'a plain error' => ['The mailbox is full', $start.'The mailbox is full.'];
        yield 'an error that is a sentence' => ['Is the mailbox full?', $start.'Is the mailbox full?'];
        yield 'an address with a key' => ['No answer from "https://user:pass@api.example.org:8443/v1?key=abc" in time', $start.'No answer from "api.example.org:8443" in time.'];
        yield 'a quote inside the address' => ['No answer from https://x.org/Orders(\'4\')?key=abc.', $start.'No answer from x.org.'];
        yield 'an at sign after the host' => ['No answer from https://x.org?mail=a@b.c&key=abc', $start.'No answer from x.org.'];
        yield 'an escaped address' => ['{"url":"https:\/\/x.org\/a?key=abc"}', $start.'{"url":"x.org"}.'];
        yield 'an address without a name' => ['No answer from http://[::1]:80/a?key=abc', $start.'No answer from [::1].'];
        yield 'an address inside a sentence' => ['Closed (see [Help](https://x.org/a), or ask Ada)', $start.'Closed (see [Help](x.org), or ask Ada)'];
        yield 'a link into the app' => ['The tool is blocked. [Change permission](/connections/5)', $start.'The tool is blocked. [Change permission](/connections/5)'];
        yield 'no reason' => [null, 'A step failed after approval.'];
    }

    /** An answer written after the failure could read as if the step had worked. */
    #[DataProvider('reasonsOfAFailedStep')]
    public function testTheChatGetsOnlyTheSentenceOfTheFailedStep(?string $error, string $expected): void
    {
        [$run, $task, $approval] = self::waitingRun();
        $task->setChatId(31);
        $posted = [];

        $this->resumeService($run, $task, $approval, $this->chatReply((new Chat())->setUserId(9), $posted), $this->verifiedOwner(), step: 'failed', result: 'The page was created.', otherSteps: ['n3' => 'done'], stepError: $error)->resume(8, 'n2', 1);

        self::assertSame([$expected], array_map(static fn (Message $message): string => $message->getText(), $posted));
    }

    /** The inbox keeps the start of a sentence that does not fit its column. */
    public function testALongReasonFitsTheApproval(): void
    {
        [$run, $task, $approval] = self::waitingRun();
        $posted = [];

        $this->resumeService($run, $task, $approval, $this->chatReply(null, $posted), $this->verifiedOwner(), step: 'failed', stepError: str_repeat('ä', 900))->resume(8, 'n2', 1);

        self::assertSame(191, mb_strlen((string) $approval->getResultRef()));
        self::assertLessThan(600, mb_strlen((string) $run->getError()));
    }

    public function testTheChatGetsTheFileTheStepsAfterAnApprovalMade(): void
    {
        [$run, $task, $approval] = self::waitingRun();
        $task->setChatId(31);
        $posted = [];
        $picture = ['path' => '/api/v1/files/uploads/09/cat.png', 'type' => 'image', 'local_path' => '09/cat.png'];

        $this->resumeService($run, $task, $approval, $this->chatReply((new Chat())->setUserId(9), $posted), $this->verifiedOwner(), files: [$picture])->resume(8, 'n2', 1);

        self::assertSame([[self::RESULT, $picture['path']]], array_map(static fn (Message $message): array => [$message->getText(), $message->getFilePath()], $posted));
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
        self::assertSame(Approval::STATUS_EXECUTED, $approval->getStatus(), 'the approved step ran');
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

        $this->resumeService($run, $task, $approval, $this->chatReply($chat, $posted, messages: $this->conversation($chat, $shown)), $this->verifiedOwner(), result: $result)->resume(8, 'n2', 1);

        self::assertCount($posts, $posted);
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus());
        foreach ($posted as $message) {
            self::assertSame(5, $message->getTrackingId(), 'The next resume finds this reply by the tracking id of the question.');
        }
    }

    public function testATaskWithoutAChatPostsNothingAndStillCompletes(): void
    {
        [$run, $task, $approval] = self::waitingRun();
        $posted = [];

        $this->resumeService($run, $task, $approval, $this->chatReply(null, $posted), $this->verifiedOwner())->resume(8, 'n2', 1);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus());
        self::assertSame([], $posted);
    }

    /** A research run posts its report itself, before the task goes on. */
    public function testAReportTheChatAlreadyShowsIsNotPostedAgain(): void
    {
        [$run, $task, $approval] = self::waitingRun(messageId: 70);
        $task->setChatId(31);
        $chat = (new Chat())->setUserId(9);
        $posted = [];
        $this->resumeService($run, $task, $approval, $this->chatReply($chat, $posted, messages: $this->conversation($chat, 'Waiting for your approval.')), $this->verifiedOwner(), report: self::RESULT)->resume(8, 'n2', 1);

        self::assertSame([], $posted);
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus());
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

        return new SavedTaskResumeReply($chats, $em, new NullLogger(), new SavedTaskResultMail($mail, new NullLogger(), ApprovalsTranslator::taskWording()), $this->openToolGate(), $messages ?? $this->createStub(MessageRepository::class), new SavedTaskReplyFiles($this->createStub(GeneratedFileRegistrar::class), $this->createStub(FileRepository::class)), ApprovalsTranslator::taskWording());
    }

    /** Message 70 asked for the report, and the reply at the pause shows this text. */
    private function conversation(Chat $chat, string $shown): MessageRepository
    {
        $question = (new Message())->setTrackingId(5)->setChat($chat)->setDirection('IN')->setText('Weekly report, please');
        $reply = (new Message())->setTrackingId(5)->setChat($chat)->setDirection('OUT')->setText($shown);
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnCallback(static fn (int $id): ?Message => 70 === $id ? $question : null);
        $messages->method('findByTrackingId')->willReturnCallback(static fn (int $id): array => 5 === $id ? [$question, $reply] : []);

        return $messages;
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
        $mismatch = ['This approval no longer matches the step, so the step did not run.', 'Diese Freigabe passt nicht mehr zu dem Schritt, deshalb wurde er nicht ausgeführt.'];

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

    /** Asked for before the update, when the row kept only the masked copy. */
    public function testAStepWhoseApprovedArgumentsAreLostDoesNotRun(): void
    {
        $plan = TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => 'n2', 'tasks' => [
            ['id' => 'n2', 'capability' => 'email_me', 'depends_on' => [], 'inputs' => [], 'params' => []],
        ]]);
        [$run, $task] = self::waitingRun();
        $approval = self::approval(ownerId: 9, requestedBy: 'task_run:8:n2', approved: true, tool: 'skill:email_me');
        $approval->setArgs(['subject' => ApprovalArgsRedactor::MASK]);

        $this->refusingService($run, $task, $approval, $plan, PolicyOutcome::Auto, 'de', runsTheStep: false)->resume(8, 'n2', 1);

        $sentence = 'Was du freigegeben hast, lässt sich nicht mehr vollständig lesen, deshalb wurde der Schritt nicht ausgeführt. Starte die Aufgabe neu, um ihn erneut freizugeben.';
        self::assertSame([SavedTaskRun::STATUS_FAILED, $sentence], [$run->getStatus(), $run->getError()]);
        self::assertSame([Approval::STATUS_FAILED, $sentence], [$approval->getStatus(), $approval->getResultRef()]);
    }

    /** The card shows the subject masked; the step mails the one that was asked for. */
    public function testTheApprovedStepRunsWithTheRealArguments(): void
    {
        $asked = ['subject' => str_repeat('a1B2', 10), 'body' => 'Hello'];
        [$run, $task, $approval] = self::waitingRun();
        $approval->setArgs((new ApprovalArgsRedactor())->redact($asked));
        ApprovalArgsFactory::create()->seal($approval, $asked);
        $captured = null;
        $posted = [];

        $this->resumeService($run, $task, $approval, $this->chatReply(null, $posted), capturedArgs: $captured)->resume(8, 'n2', 1);

        self::assertSame($asked, $captured);
        self::assertSame(Approval::STATUS_EXECUTED, $approval->getStatus());
        self::assertNull($approval->getSealedArgs());
    }

    public function testAUsageLimitKeepsTheHistoryOfTheRun(): void
    {
        [$run, $task, $approval] = self::waitingRun(messageId: 70);
        $snapshot = $run->getPlanSnapshot();

        $this->refusingService($run, $task, $approval, TaskPlan::singleChatPlan(), PolicyOutcome::Auto, 'de', withinLimit: false)->resume(8, 'n2', 1);

        $sentence = 'Das Nutzungslimit ist erreicht, deshalb wurde dieser Schritt nicht ausgeführt.';
        self::assertSame([SavedTaskRun::STATUS_FAILED, $sentence, 70, $snapshot], [$run->getStatus(), $run->getError(), $run->getMessageId(), $run->getPlanSnapshot()]);
        self::assertSame(Approval::STATUS_FAILED, $approval->getStatus());
    }

    /**
     * @return iterable<string, array{NodeResult, string}>
     */
    public static function whatAStoppedWorkerLeft(): iterable
    {
        $unknown = 'The step was started, but its result was not saved. Check it before you start the task again.';

        yield 'the step was started' => [NodeResult::running(), $unknown];
        yield 'the step ran' => [NodeResult::ok('Mail sent'), $unknown];
        yield 'the step was not to run' => [NodeResult::skipped('The usage limit was reached, so this step did not run.'), 'The usage limit was reached, so this step did not run.'];
    }

    /** A worker was stopped before the run was recorded: another try ends the run and never runs the step again. */
    #[DataProvider('whatAStoppedWorkerLeft')]
    public function testAStepIsNeverStartedTwice(NodeResult $left, string $sentence): void
    {
        [$run, $task, $approval] = self::waitingRun(messageId: 70);
        $plan = TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => 'n2', 'tasks' => [['id' => 'n2', 'capability' => 'email_me']]]);

        $this->refusingService($run, $task, $approval, $plan, PolicyOutcome::Auto, 'en', $left)->resume(8, 'n2', 1);

        self::assertSame([SavedTaskRun::STATUS_FAILED, $sentence], [$run->getStatus(), $run->getError()]);
        self::assertSame([Approval::STATUS_FAILED, $sentence], [$approval->getStatus(), $approval->getResultRef()]);
    }

    /**
     * @return iterable<string, array{\Throwable, string, string}>
     */
    public static function agentsThatCannotAct(): iterable
    {
        yield 'paused, German account' => [AgentPausedException::forId(4), 'de', 'Der Agent dieser Aufgabe ist pausiert, deshalb wurden die übrigen Schritte nicht ausgeführt.'];
        yield 'paused' => [AgentPausedException::forId(4), 'en', 'The agent of this task is paused, so the remaining steps did not run.'];
        yield 'no longer shared with the owner' => [AgentNotAccessibleException::forId(4), 'en', 'The agent of this task can no longer be used, so the remaining steps did not run.'];
    }

    /** The agent was paused or withdrawn while the run waited: the approved step does not run without it (#4095). */
    #[DataProvider('agentsThatCannotAct')]
    public function testAnAgentThatCannotActAnyMoreEndsTheRunWithItsReason(\Throwable $refusal, string $locale, string $sentence): void
    {
        [$run, $task, $approval] = self::waitingRun(messageId: 70);
        $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'cron', 'expression' => '0 7 * * *', 'tz' => 'UTC', 'agentId' => 4]);
        $plan = TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => 'n2', 'tasks' => [['id' => 'n2', 'capability' => 'email_me']]]);
        $agent = $this->createStub(AgentPinResolver::class);
        $agent->method('resolve')->willThrowException($refusal);

        $this->refusingService($run, $task, $approval, $plan, PolicyOutcome::Auto, $locale, withinLimit: true, agent: $agent, runsTheStep: false)->resume(8, 'n2', 1);

        self::assertSame([SavedTaskRun::STATUS_FAILED, $sentence], [$run->getStatus(), $run->getError()]);
        self::assertSame([Approval::STATUS_FAILED, $sentence], [$approval->getStatus(), $approval->getResultRef()]);
        self::assertSame(1, $task->getConsecutiveFailures());
    }

    private function refusingService(SavedTaskRun $run, SavedTask $task, Approval $approval, TaskPlan $plan, PolicyOutcome $policy, string $locale, ?NodeResult $ranBefore = null, bool $withinLimit = true, ?AgentPinResolver $agent = null, bool $runsTheStep = true): SavedTaskResumeService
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
        $context = new NodeContext($this->createStub(Message::class), [], 9, [], []);
        if (null !== $ranBefore) {
            $context->setResult('n2', $ranBefore);
        }
        $rehydrator->method('fromRun')->willReturn($context);
        $executor = $this->createMock(DagExecutor::class);
        $executor->expects(null === $ranBefore && $withinLimit && $runsTheStep ? self::atMost(1) : self::never())->method('resume')->willReturn(['content' => '', 'node_statuses' => ['n2' => 'failed'], 'all_failed' => true]);
        $rateLimits = $this->createStub(RateLimitService::class);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => $withinLimit]);
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn($this->createStub(ToolDescriptor::class));
        $approvalPolicy = $this->createStub(ApprovalPolicy::class);
        $approvalPolicy->method('decide')->willReturn($policy);
        $reply = new SavedTaskResumeReply(
            $this->createStub(ChatRepository::class),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            $this->createStub(SavedTaskResultMail::class),
            $this->openToolGate(),
            $this->createStub(MessageRepository::class),
            $this->createStub(SavedTaskReplyFiles::class),
            ApprovalsTranslator::taskWording(),
        );

        $users = $this->accountsSpeaking($locale, 9);
        $store = $this->createStub(TaskPlanStore::class);

        return new SavedTaskResumeService(
            $runs,
            $tasks,
            $users,
            $approvals,
            $planFactory,
            new SavedTaskContinuation($rehydrator, $executor, $store, $this->agentPinOn($agent)),
            $rateLimits,
            new NullLogger(),
            new ApprovedStepCheck($registry, $approvalPolicy, new StepInputResolver(), $reply, ApprovalArgsFactory::create()),
            $reply,
            $this->pausedRunOn($runs, $approvals, $store),
            $this->runOutcomeOn($runs, $tasks, $users, $approvals, $store),
            $this->stepCardsOn($store),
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
     * @param array<string, mixed>|null  $capturedOptions receives the options the resumed steps run with
     * @param string                     $step            how step n2 ends: done, failed or waiting_approval
     * @param array<string, string>      $otherSteps      how the other steps stand
     * @param string|null                $report          what a research step before the pause delivered
     * @param list<array<string, mixed>> $files           what the steps after the pause made
     * @param array<string, mixed>|null  $capturedArgs    receives what the approved step runs with
     */
    private function resumeService(SavedTaskRun $run, SavedTask $task, Approval $approval, SavedTaskResumeReply $reply, ?User $owner = null, ?array &$capturedOptions = null, string $step = 'done', string $result = self::RESULT, ?\Closure $onSave = null, array $otherSteps = [], ?string $stepError = null, ?string $report = null, array $files = [], ?array &$capturedArgs = null): SavedTaskResumeService
    {
        $plan = TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => 'n2', 'tasks' => [
            ['id' => 'n1', 'capability' => null === $report ? 'chat' : 'research'],
            ['id' => 'n2', 'capability' => 'email_me', 'depends_on' => ['n1']],
        ]]);
        $store = $this->createMock(TaskPlanStore::class);
        $store->expects(null === $run->getMessageId() ? self::never() : self::once())->method('storeResumed')->with($run->getMessageId(), $plan);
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
        $approvals->expects(self::once())->method('save')->willReturnCallback(static fn () => null === $onSave ? null : $onSave());

        $rateLimits = $this->createMock(RateLimitService::class);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);

        $registry = $this->createMock(ToolRegistry::class);
        $registry->method('get')->willReturn($this->createStub(ToolDescriptor::class));

        $planFactory = $this->createMock(SavedTaskPlanFactory::class);
        // The run goes on with the plan it paused in, not one built afresh.
        $planFactory->expects(self::once())
            ->method('forRun')
            ->with(self::identicalTo($task), self::identicalTo($run->getPlanSnapshot()))
            ->willReturn($plan);

        $rehydrator = $this->createMock(NodeContextRehydrator::class);
        $rehydrator->expects(self::once())
            ->method('fromRun')
            ->willReturnCallback(function (SavedTaskRun $resumed, array $options) use (&$capturedOptions, $report): NodeContext {
                $capturedOptions = $options;

                $context = new NodeContext($this->createStub(Message::class), [], 9, [], $options);
                if (null !== $report) {
                    $context->setResult('n1', NodeResult::ok($report));
                }

                return $context;
            });

        $executor = $this->createMock(DagExecutor::class);
        $executor->expects(self::once())
            ->method('resume')
            ->willReturnCallback(static function (TaskPlan $plan, NodeContext $context, string $nodeId, array $args) use ($step, $stepError, $otherSteps, $result, $files, &$capturedArgs): array {
                $capturedArgs = $args;
                if (null !== $stepError) {
                    $context->setResult('n2', NodeResult::failed($stepError));
                }

                return [
                    'content' => $result,
                    'files' => $files,
                    'node_statuses' => [...$otherSteps, 'n2' => $step],
                    'all_failed' => 'failed' === $step && [] === $otherSteps,
                ];
            });

        return new SavedTaskResumeService(
            $runs,
            $tasks,
            $users,
            $approvals,
            $planFactory,
            new SavedTaskContinuation($rehydrator, $executor, $store, $this->agentPinOn()),
            $rateLimits,
            new NullLogger(),
            new ApprovedStepCheck($registry, $this->createStub(ApprovalPolicy::class), new StepInputResolver(), $reply, ApprovalArgsFactory::create()),
            $reply,
            $this->pausedRunOn($runs, $approvals, $store),
            $this->runOutcomeOn($runs, $tasks, $users, $approvals, $store),
            $this->stepCardsOn($store),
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
