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
use App\Service\Message\Processing\TurnDispatcher;
use App\Service\Multitask\TaskPlanStore;
use App\Service\RateLimitService;
use App\Service\SavedTask\SavedTaskAgentPin;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskOutcomeNarrator;
use App\Service\SavedTask\SavedTaskReplyFiles;
use App\Service\SavedTask\SavedTaskResultMail;
use App\Service\SavedTask\SavedTaskRunner;
use App\Tests\Support\ApprovalsTranslator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A run that pauses keeps the agent its first steps ran with, so the steps
 * after the pause do not depend on what the task says by then (#4095).
 */
final class SavedTaskRunnerPausedRunAgentTest extends TestCase
{
    private const OWNER_ID = 9;
    private const TASK_ID = 11;
    private const AGENT_ID = 42;

    public function testAPausedRunKeepsTheAgentItStartedWith(): void
    {
        $runner = $this->runner(['language' => 'en', 'topic' => 'general', 'agent_id' => self::AGENT_ID]);

        $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', 'manual');

        self::assertSame('waiting_approval', $result['run']->getStatus());
        self::assertSame(self::AGENT_ID, $result['run']->getPlanSnapshot()[SavedTaskAgentPin::RUN_AGENT] ?? null);
    }

    /** A schedule an agent made runs on the agent's own Task Prompt, past the classifier. */
    public function testAPausedRunOnTheAgentsOwnPromptKeepsTheAgentItRanFor(): void
    {
        $runner = $this->runner(['language' => 'en', 'topic' => 'agent:reporter', 'source' => 'saved_task', TurnDispatcher::SAVED_TASK_AGENT => self::AGENT_ID]);

        $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', 'manual');

        self::assertSame(self::AGENT_ID, $result['run']->getPlanSnapshot()[SavedTaskAgentPin::RUN_AGENT] ?? null);
    }

    public function testAPausedRunWithoutAnAgentKeepsNone(): void
    {
        $runner = $this->runner(['language' => 'en', 'topic' => 'general']);

        $result = $runner->run(self::OWNER_ID, self::TASK_ID, '', 'manual');

        self::assertSame('waiting_approval', $result['run']->getStatus());
        // The run keeps that it had none: a snapshot without the key is one from before the agent was kept.
        $snapshot = $result['run']->getPlanSnapshot() ?? [];
        self::assertArrayHasKey(SavedTaskAgentPin::RUN_AGENT, $snapshot);
        self::assertNull($snapshot[SavedTaskAgentPin::RUN_AGENT]);
    }

    /**
     * @param array<string, mixed> $classification what the first steps were routed with
     */
    private function runner(array $classification): SavedTaskRunner
    {
        $task = new SavedTask(self::OWNER_ID, 4, 'Morning report');
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, self::TASK_ID);
        $task->setChatId(77);

        $user = $this->createStub(User::class);
        $user->method('isActive')->willReturn(true);
        $user->method('getId')->willReturn(self::OWNER_ID);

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

        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('process')->willReturn([
            'success' => true,
            'response' => [
                'content' => '',
                'metadata' => ['multitask' => ['node_statuses' => ['step_1' => 'done', 'step_2' => 'waiting_approval']]],
            ],
            'classification' => $classification,
        ]);

        $planStore = $this->createStub(TaskPlanStore::class);
        $planStore->method('loadCards')->willReturn([
            ['nodeId' => 'step_1', 'capability' => 'chat', 'kind' => 'text', 'state' => 'done'],
            ['nodeId' => 'step_2', 'capability' => 'tool_call', 'kind' => 'text', 'state' => 'waiting_approval'],
        ]);

        $persisted = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        // Like the real flush: a new message gets its id.
        $em->method('flush')->willReturnCallback(static function () use (&$persisted): void {
            foreach ($persisted as $i => $entity) {
                if ($entity instanceof Message && null === $entity->getId()) {
                    (new \ReflectionProperty(Message::class, 'id'))->setValue($entity, 1000 + $i);
                }
            }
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
            new SavedTaskResultMail($this->createStub(InternalEmailService::class), new NullLogger(), ApprovalsTranslator::taskWording()),
            new NullLogger(),
            new SavedTaskOutcomeNarrator(ApprovalsTranslator::taskWording()),
        );
    }
}
