<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\FileRepository;
use App\Repository\PromptRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;
use App\Service\Email\InternalEmailService;
use App\Service\Media\GeneratedFileRegistrar;
use App\Service\Message\MessageProcessor;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\ResultAssembler;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\TaskPlanStore;
use App\Service\RateLimitService;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskDelivery;
use App\Service\SavedTask\SavedTaskDisabledException;
use App\Service\SavedTask\SavedTaskOutcomeNarrator;
use App\Service\SavedTask\SavedTaskReplyFiles;
use App\Service\SavedTask\SavedTaskResultMail;
use App\Service\SavedTask\SavedTaskRunner;
use App\Service\Usage\RecordedUsage;
use App\Tests\Support\ApprovalsTranslator;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A run in which no step succeeded is a failed run: it is listed as failed
 * with the reason of the step, and three in a row pause the task (#4096).
 * A task that is turned off or paused starts by hand only, and such a run
 * counts like any other (#4118).
 */
final class SavedTaskRunnerNothingSucceededTest extends TestCase
{
    private const OWNER_ID = 9;
    private const TASK_ID = 11;
    private const STEP_ERROR = 'The tool answered HTTP 404 from https://tools.example.org/hook?key=abc';

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $mails = [];

    /** @var list<object> */
    private array $persisted = [];

    /** @var list<string> the usage actions the run recorded */
    private array $usage = [];

    /** @var list<array<string, mixed>> the options of each turn the runner handed to the processor */
    private array $processed = [];

    public function testARunWhoseOnlyStepFailedEndsAsFailedAndCounts(): void
    {
        $task = $this->task();
        $runner = $this->runner($task, $this->processorResult(['step_1' => 'failed'], allFailed: true));

        $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', 'manual');

        self::assertSame('failed', $result['run']->getStatus());
        // The reason of the step, without the rest of its address.
        self::assertSame(
            'The connected action did not complete: The tool answered HTTP 404 from tools.example.org.',
            $result['run']->getError(),
        );
        self::assertSame(1, $task->getConsecutiveFailures());
        self::assertFalse($task->isAutoPaused());
        self::assertSame([], $this->mails);
        // The answer in the task's chat stays as it is.
        self::assertSame(['I could not complete this.'], $this->replies());
        // The run was served: it counts against the message allowance.
        self::assertSame(['MESSAGES'], $this->usage);
    }

    public function testTheThirdRunInARowPausesTheTaskAndMailsTheOwner(): void
    {
        $task = $this->task();
        $runner = $this->runner($task, $this->processorResult(['step_1' => 'failed'], allFailed: true));

        for ($i = 0; $i < 3; ++$i) {
            $runner->run(self::OWNER_ID, self::TASK_ID, '', SavedTask::TRIGGER_SCHEDULE);
        }

        self::assertSame(3, $task->getConsecutiveFailures());
        self::assertTrue($task->isAutoPaused());
        self::assertFalse($task->isEnabled());
        self::assertCount(1, $this->mails);
        self::assertSame('Saved Task paused: Morning report', $this->mails[0][1]);
        self::assertStringContainsString('The tool answered HTTP 404 from tools.example.org.', $this->mails[0][2]);
    }

    public function testAGermanOwnerReadsTheRunAndThePauseMailInGerman(): void
    {
        $task = $this->task();
        $runner = $this->runner($task, $this->processorResult(['step_1' => 'failed'], allFailed: true), 'de');

        $result = null;
        for ($i = 0; $i < 3; ++$i) {
            $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', SavedTask::TRIGGER_SCHEDULE);
        }

        // The step's own reason is the tool's sentence and stays as it came.
        $reason = 'Nicht abgeschlossen: verbundene Aktion. Grund: The tool answered HTTP 404 from tools.example.org.';
        self::assertSame($reason, $result['run']->getError());
        self::assertCount(1, $this->mails);
        self::assertSame('Gespeicherte Aufgabe pausiert: Morning report', $this->mails[0][1]);
        self::assertSame(
            "Die gespeicherte Aufgabe „Morning report“ wurde nach wiederholten Fehlern automatisch pausiert.\n\nGrund: {$reason}\n\nUnter KI-Anweisungen kannst du sie fortsetzen.",
            $this->mails[0][2],
        );
    }

    /**
     * A tool the other system refused, and a text step after it that says
     * so. The step editor links every step to the one before it, so a task
     * with a tool and a text always ends like this. Read through the real
     * assembler: the text step finished, and the run is a failure (#4189).
     */
    public function testARefusedToolFollowedByATextStepCountsAsAFailureAndTheThirdPausesTheTask(): void
    {
        $task = $this->task();
        $runner = $this->runner($task, $this->refusedToolThenText());

        $result = null;
        for ($i = 0; $i < 3; ++$i) {
            $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', SavedTask::TRIGGER_SCHEDULE);
        }

        self::assertSame('failed', $result['run']->getStatus());
        self::assertSame('The connected action did not complete: The tool answered HTTP 404 from tools.example.org.', $result['run']->getError());
        self::assertSame(3, $task->getConsecutiveFailures());
        self::assertTrue($task->isAutoPaused());
        self::assertFalse($task->isEnabled());
        self::assertCount(1, $this->mails, 'the pause notice, and no result mail');
        self::assertSame('Saved Task paused: Morning report', $this->mails[0][1]);
        self::assertStringContainsString('The tool answered HTTP 404 from tools.example.org.', $this->mails[0][2]);
        // The answer in the task's chat stays as the text step wrote it.
        self::assertSame(array_fill(0, 3, 'The lookup did not work: the tool answered HTTP 404.'), $this->replies());
    }

    /**
     * @return array<string, mixed> what the processor answers for a refused tool and a text step on it
     */
    private function refusedToolThenText(): array
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'step_2',
            'tasks' => [
                ['id' => 'step_1', 'capability' => 'tool_call', 'params' => ['tool' => 'crm_lookup']],
                ['id' => 'step_2', 'capability' => 'chat', 'depends_on' => ['step_1'], 'inputs' => ['text' => '$step_1.text']],
            ],
        ]);
        $message = $this->createStub(Message::class);
        $message->method('getText')->willReturn('Send the morning report');
        $message->method('getFileText')->willReturn('');
        $message->method('getFile')->willReturn(0);
        $message->method('getFilePath')->willReturn('');
        $message->method('getFiles')->willReturn(new ArrayCollection());
        $message->method('getLanguage')->willReturn('en');
        $context = new NodeContext($message, [], self::OWNER_ID, [], ['saved_task' => true]);
        $context->setResult('step_1', NodeResult::reportableFailure(self::STEP_ERROR));
        $context->setResult('step_2', NodeResult::ok('The lookup did not work: the tool answered HTTP 404.'));
        $assembled = (new ResultAssembler())->assemble($plan, $context);

        return [
            'success' => true,
            'response' => ['content' => $assembled['content'], 'metadata' => $assembled['metadata']],
            'classification' => ['language' => 'en', 'topic' => 'general'],
        ];
    }

    public function testOneFinishedAndOneFailedStepStayCompleted(): void
    {
        $task = $this->task();
        $task->recordFailure();
        $runner = $this->runner($task, $this->processorResult(['step_1' => 'done', 'step_2' => 'failed'], allFailed: false));

        $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', 'manual');

        self::assertSame('completed', $result['run']->getStatus());
        self::assertNull($result['run']->getError());
        self::assertSame(0, $task->getConsecutiveFailures());
        self::assertSame(['MESSAGES'], $this->usage);
    }

    public function testAFailedRunIsNotMailedAsAResult(): void
    {
        $task = $this->task();
        (new SavedTaskDelivery())->apply($task, SavedTaskDelivery::EMAIL);
        $runner = $this->runner($task, $this->processorResult(['step_1' => 'failed'], allFailed: true));

        $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', 'manual');

        self::assertSame('failed', $result['run']->getStatus());
        self::assertSame([], $this->mails);
    }

    public function testATaskPausedAfterThreeFailuresStaysPausedWhenARunByHandFailsAgain(): void
    {
        $task = $this->task();
        $runner = $this->runner($task, $this->processorResult(['step_1' => 'failed'], allFailed: true));
        for ($i = 0; $i < SavedTask::AUTO_PAUSE_AFTER; ++$i) {
            $runner->run(self::OWNER_ID, self::TASK_ID, '', SavedTask::TRIGGER_SCHEDULE);
        }
        self::assertTrue($task->isAutoPaused());
        self::assertCount(1, $this->mails);

        $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', SavedTask::TRIGGER_MANUAL);

        self::assertSame('failed', $result['run']->getStatus());
        // A try by hand on a task that is off does not count (#4132).
        self::assertSame(SavedTask::AUTO_PAUSE_AFTER, $task->getConsecutiveFailures());
        self::assertTrue($task->isAutoPaused());
        self::assertFalse($task->isEnabled());
        // The run names its task, so the steps of the task are the ones that ran.
        self::assertSame(self::TASK_ID, $this->processed[SavedTask::AUTO_PAUSE_AFTER]['saved_task_id']);
        // The owner heard about the pause once, not again for a try by hand.
        self::assertCount(1, $this->mails);
    }

    public function testRunNowRunsATaskThatIsTurnedOffAndLeavesItOff(): void
    {
        $task = $this->task();
        $task->recordFailure();
        $task->setEnabled(false);
        $runner = $this->runner($task, $this->processorResult(['step_1' => 'done'], allFailed: false));

        $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', SavedTask::TRIGGER_MANUAL);

        self::assertSame('completed', $result['run']->getStatus());
        self::assertSame(self::TASK_ID, $this->processed[0]['saved_task_id']);
        // Its steps ran and went well: the count is cleared. Turning the task on stays with its owner.
        self::assertSame(0, $task->getConsecutiveFailures());
        self::assertFalse($task->isEnabled());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function automaticStarts(): iterable
    {
        yield 'a schedule' => [SavedTask::TRIGGER_SCHEDULE];
        yield 'a webhook' => [SavedTask::TRIGGER_WEBHOOK];
        yield 'a mailbox' => [SavedTask::TRIGGER_INBOUND_EMAIL];
        yield 'a watched page or folder' => [SavedTask::TRIGGER_FILE_EVENT];
        yield 'a start nobody names yet' => ['something_new'];
    }

    #[DataProvider('automaticStarts')]
    public function testAnAutomaticStartDoesNotRunATaskThatIsTurnedOff(string $trigger): void
    {
        $task = $this->task();
        $task->recordFailure();
        $task->setEnabled(false);
        $runner = $this->runner($task, $this->processorResult(['step_1' => 'done'], allFailed: false));

        try {
            $runner->run(self::OWNER_ID, self::TASK_ID, '', $trigger);
            self::fail('The start should have been refused.');
        } catch (SavedTaskDisabledException $e) {
            self::assertSame('This task is turned off.', $e->getMessage());
        }

        // Nothing ran, nothing was counted, and the task is as it was.
        self::assertSame([], $this->processed);
        self::assertSame([], $this->usage);
        self::assertSame([], $this->persisted);
        self::assertSame(1, $task->getConsecutiveFailures());
        self::assertFalse($task->isEnabled());
    }

    #[DataProvider('automaticStarts')]
    public function testAnAutomaticStartRunsATaskThatIsTurnedOn(string $trigger): void
    {
        $task = $this->task();
        $runner = $this->runner($task, $this->processorResult(['step_1' => 'done'], allFailed: false));

        $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', $trigger);

        self::assertSame('completed', $result['run']->getStatus());
        self::assertCount(1, $this->processed);
    }

    private function task(): SavedTask
    {
        $task = new SavedTask(self::OWNER_ID, 4, 'Morning report');
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, self::TASK_ID);
        $task->setChatId(77);

        return $task;
    }

    /**
     * @param array<string, string> $statuses
     *
     * @return array<string, mixed>
     */
    private function processorResult(array $statuses, bool $allFailed): array
    {
        return [
            'success' => true,
            'response' => [
                'content' => 'I could not complete this.',
                'metadata' => [
                    'multitask' => [
                        'node_statuses' => $statuses,
                        'partial_failure' => true,
                        'no_step_succeeded' => $allFailed,
                    ],
                ],
            ],
            'classification' => ['language' => 'en', 'topic' => 'general'],
        ];
    }

    /**
     * @param array<string, mixed> $processorResult
     */
    private function runner(SavedTask $task, array $processorResult, string $locale = 'en'): SavedTaskRunner
    {
        $user = $this->createStub(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('getId')->willReturn(self::OWNER_ID);
        $user->method('getMail')->willReturn('demo@synaplan.com');
        $user->method('isEmailVerified')->willReturn(true);
        $user->method('getLocale')->willReturn($locale);

        $prompt = $this->createStub(Prompt::class);
        $prompt->method('isEnabled')->willReturn(true);
        $prompt->method('getTopic')->willReturn('saved-1');
        $prompt->method('getPrompt')->willReturn('Send the morning report');

        $chat = $this->createStub(Chat::class);
        $chat->method('getUserId')->willReturn(self::OWNER_ID);
        $chat->method('getId')->willReturn(77);

        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturn($chat);
        $tasks = $this->createStub(SavedTaskRepository::class);
        $tasks->method('findByIdAndOwner')->willReturn($task);
        $config = $this->createStub(SavedTaskConfig::class);
        $config->method('isEnabled')->willReturn(true);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);
        $prompts = $this->createStub(PromptRepository::class);
        $prompts->method('find')->willReturn($prompt);
        $rateLimits = $this->createStub(RateLimitService::class);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true]);
        $rateLimits->method('recordUsage')->willReturnCallback(function (User $user, string $action): RecordedUsage {
            $this->usage[] = $action;

            return new RecordedUsage('0', '0', 0, 0, 0);
        });
        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('process')->willReturnCallback(function (Message $message, array $options) use ($processorResult): array {
            $this->processed[] = $options;

            return $processorResult;
        });

        $cards = [];
        foreach ($processorResult['response']['metadata']['multitask']['node_statuses'] as $nodeId => $status) {
            $cards[] = ['nodeId' => $nodeId, 'capability' => 'tool_call', 'kind' => 'text', 'state' => $status]
                + ('failed' === $status ? ['error' => self::STEP_ERROR] : []);
        }
        $planStore = $this->createStub(TaskPlanStore::class);
        $planStore->method('loadCards')->willReturn($cards);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        // Like the real flush: a new message gets its id.
        $em->method('flush')->willReturnCallback(function (): void {
            foreach ($this->persisted as $i => $entity) {
                if ($entity instanceof Message && null === $entity->getId()) {
                    (new \ReflectionProperty(Message::class, 'id'))->setValue($entity, 1000 + $i);
                }
            }
        });

        $mail = $this->createStub(InternalEmailService::class);
        $mail->method('withAutomaticAgentNotice')->willReturnArgument(0);
        $mail->method('sendTaskResultEmail')->willReturnCallback(function (string $to, string $subject, string $body): void {
            $this->mails[] = [$to, $subject, $body];
        });

        return new SavedTaskRunner(
            $config,
            $tasks,
            $this->createStub(SavedTaskRunRepository::class),
            $prompts,
            $users,
            $chats,
            $em,
            $processor,
            $rateLimits,
            $planStore,
            new SavedTaskReplyFiles($this->createStub(GeneratedFileRegistrar::class), $this->createStub(FileRepository::class)),
            new SavedTaskResultMail($mail, new NullLogger(), ApprovalsTranslator::taskWording()),
            new NullLogger(),
            new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()),
        );
    }

    /**
     * @return list<string> what the run wrote into the task's chat
     */
    private function replies(): array
    {
        $replies = [];
        foreach ($this->persisted as $entity) {
            if ($entity instanceof Message && 'OUT' === $entity->getDirection()) {
                $replies[] = $entity->getText();
            }
        }

        return $replies;
    }
}
