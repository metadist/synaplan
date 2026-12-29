<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask;

use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Repository\ConfigRepository;
use App\Repository\PromptRepository;
use App\Repository\SavedTaskRepository;
use App\Service\ModelConfigService;
use App\Service\Multitask\AuthoredSavedTaskPlans;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\SavedTask\Graph\SavedTaskGraphValidator;
use App\Service\SavedTask\Graph\SavedTaskPlanFactory;
use App\Service\SavedTask\SavedTaskConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Which task gives a turn its steps (#4118). A run names its task and gets
 * that task's steps whether the task is turned on or off; a chat turn is
 * taken over by an enabled task only.
 */
final class AuthoredSavedTaskPlansTest extends TestCase
{
    private const OWNER_ID = 9;
    private const TASK_ID = 33;
    private const PROMPT_ID = 4;

    public function testARunOfATaskThatIsTurnedOffReplaysTheStepsOfTheTask(): void
    {
        $task = $this->task(enabled: false);
        $tasks = $this->createMock(SavedTaskRepository::class);
        $tasks->expects(self::once())->method('findByIdAndOwner')->with(self::TASK_ID, self::OWNER_ID)->willReturn($task);
        $tasks->expects(self::never())->method('findEnabledGraphTaskForPrompt');
        $tasks->expects(self::never())->method('findEnabledChatTaskForPrompt');

        $result = $this->plans($tasks)->plan($this->message(), [
            'topic' => 'general', 'language' => 'en', 'source' => 'ai_sorting', 'saved_task_id' => self::TASK_ID,
        ]);

        self::assertNotNull($result);
        self::assertTrue($result->authored);
        self::assertSame(['step_1', 'step_2'], array_map(static fn (TaskNode $node): string => $node->id, $result->plan->nodes));
    }

    public function testARunOfATaskThatWasPausedAfterItsFailuresReplaysTheStepsOfTheTask(): void
    {
        $task = $this->task(enabled: true);
        for ($i = 0; $i < SavedTask::AUTO_PAUSE_AFTER; ++$i) {
            $task->recordFailure();
        }
        self::assertTrue($task->isAutoPaused());
        $tasks = $this->createStub(SavedTaskRepository::class);
        $tasks->method('findByIdAndOwner')->willReturn($task);

        $result = $this->plans($tasks)->plan($this->message(), ['topic' => 'general', 'saved_task_id' => self::TASK_ID]);

        self::assertNotNull($result);
        self::assertTrue($result->authored);
    }

    public function testARunOfATaskWithoutStepsIsPlannedLikeATypedTurn(): void
    {
        $task = new SavedTask(self::OWNER_ID, self::PROMPT_ID, 'Morning report');
        $task->setEnabled(false);
        $tasks = $this->createStub(SavedTaskRepository::class);
        $tasks->method('findByIdAndOwner')->willReturn($task);

        self::assertNull($this->plans($tasks)->plan($this->message(), ['topic' => 'general', 'saved_task_id' => self::TASK_ID]));
    }

    public function testATaskOfAnotherAccountGivesTheRunNoSteps(): void
    {
        $tasks = $this->createMock(SavedTaskRepository::class);
        // The lookup is by id and owner: another account's task is not found.
        $tasks->expects(self::once())->method('findByIdAndOwner')->with(self::TASK_ID, self::OWNER_ID)->willReturn(null);

        self::assertNull($this->plans($tasks)->plan($this->message(), ['topic' => 'general', 'saved_task_id' => self::TASK_ID]));
    }

    public function testAChatTurnOnThePromptOfATaskThatIsTurnedOffIsNotTakenOver(): void
    {
        $tasks = $this->createMock(SavedTaskRepository::class);
        $tasks->expects(self::never())->method('findByIdAndOwner');
        // The lookup by topic asks for enabled tasks only, and finds none.
        $tasks->expects(self::once())->method('findEnabledChatTaskForPrompt')->with(self::PROMPT_ID, self::OWNER_ID)->willReturn(null);
        $tasks->expects(self::never())->method('findEnabledGraphTaskForPrompt');

        self::assertNull($this->plans($tasks)->plan($this->message(), ['topic' => 'saved-4', 'language' => 'en', 'source' => 'ai_sorting']));
    }

    public function testASavedTaskSourceWithoutAnIdStillAsksForAnEnabledTask(): void
    {
        $tasks = $this->createMock(SavedTaskRepository::class);
        $tasks->expects(self::never())->method('findByIdAndOwner');
        $tasks->expects(self::once())->method('findEnabledGraphTaskForPrompt')->with(self::PROMPT_ID, self::OWNER_ID)->willReturn(null);

        self::assertNull($this->plans($tasks)->plan($this->message(), ['topic' => 'saved-4', 'language' => 'en', 'source' => 'saved_task']));
    }

    private function task(bool $enabled): SavedTask
    {
        $task = new SavedTask(self::OWNER_ID, self::PROMPT_ID, 'Morning report');
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, self::TASK_ID);
        $task->setEnabled($enabled);
        $task->setGraph([
            'version' => 1,
            'trigger' => ['type' => 'manual'],
            'nodes' => [
                ['id' => 'step_1', 'capability' => 'url_fetch', 'params' => ['urls' => ['https://example.com']]],
                ['id' => 'step_2', 'capability' => 'chat', 'depends_on' => ['step_1'], 'params' => []],
            ],
        ]);

        return $task;
    }

    private function plans(SavedTaskRepository $tasks): AuthoredSavedTaskPlans
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn('true');
        $prompt = $this->createStub(Prompt::class);
        $prompt->method('getId')->willReturn(self::PROMPT_ID);
        $prompts = $this->createStub(PromptRepository::class);
        $prompts->method('findByTopicAndUser')->willReturn($prompt);
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getEffectiveUserIdForMessage')->willReturn(self::OWNER_ID);

        return new AuthoredSavedTaskPlans(
            new SavedTaskConfig($config),
            $tasks,
            $prompts,
            new SavedTaskPlanFactory(new SavedTaskGraphValidator()),
            $models,
            new NullLogger(),
        );
    }

    private function message(): Message
    {
        $message = $this->createStub(Message::class);
        $message->method('getId')->willReturn(123);

        return $message;
    }
}
