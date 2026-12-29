<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Repository\SearchResultRepository;
use App\Service\Agent\AgentConfig;
use App\Service\Message\AttachmentSearchContextResolver;
use App\Service\Message\ConversationSummaryService;
use App\Service\Message\InferenceRouter;
use App\Service\Message\MessageClassifier;
use App\Service\Message\MessagePreProcessor;
use App\Service\Message\MessageProcessor;
use App\Service\Message\Processing\TurnDispatcher;
use App\Service\Message\SearchQueryGenerator;
use App\Service\ModelConfigService;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\TaskPlanExecutor;
use App\Service\Multitask\TaskPlanner;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Prompt\PromptService;
use App\Service\Research\UrlContentService;
use App\Service\SavedTask\SavedTaskAgentPin;
use App\Service\Search\BraveSearchService;
use App\Tests\Support\MessageProcessorFactory;
use App\Tests\Support\WebSearchGatewayFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A schedule an agent made runs on the agent's own Task Prompt. Such a turn
 * skips the classifier, so nothing but the options names its agent. The run
 * still has to know that agent when it pauses (#4095): the classification the
 * processor returns carries it, and only while the agent applied to the turn.
 */
final class SavedTaskRunAgentTagTest extends TestCase
{
    private const OWNER_ID = 9;
    private const AGENT_ID = 4;

    /**
     * @return iterable<string, array{bool, array<string, mixed>, ?int}>
     */
    public static function starts(): iterable
    {
        $agentPrompt = ['fixed_task_prompt' => 'agent:reporter', 'agentId' => self::AGENT_ID];

        yield 'the agent applies' => [true, $agentPrompt, self::AGENT_ID];
        yield 'agents are turned off for the account' => [false, $agentPrompt, null];
        yield 'a Task Prompt of its own owns the turn' => [true, ['fixed_task_prompt' => 'meetings', 'agentId' => self::AGENT_ID], null];
        yield 'the task names no agent' => [true, ['fixed_task_prompt' => 'agent:reporter'], null];
    }

    /**
     * @param array<string, mixed> $startOptions what the run says about its prompt and its agent
     */
    #[DataProvider('starts')]
    public function testAPausingRunKeepsTheAgentThatAppliedToItsFixedPromptTurn(bool $agentsOn, array $startOptions, ?int $kept): void
    {
        $result = $this->processor($agentsOn)->process(self::message(), $startOptions + ['saved_task' => true, 'saved_task_id' => 11]);

        self::assertTrue($result['success'], (string) ($result['error'] ?? ''));
        self::assertSame('saved_task', $result['classification']['source'] ?? null);
        self::assertSame($kept, $result['classification'][TurnDispatcher::SAVED_TASK_AGENT] ?? null);
        self::assertSame([SavedTaskAgentPin::RUN_AGENT => $kept], SavedTaskAgentPin::runAgent($result['classification']));
    }

    /** A chat turn is no run: an agent in its options tags nothing. */
    public function testOnlyASavedTaskRunIsTagged(): void
    {
        self::assertSame(['topic' => 'general'], TurnDispatcher::tagSavedTaskRun(['topic' => 'general'], ['agentId' => self::AGENT_ID]));
        self::assertSame(
            ['topic' => 'general', 'saved_task_id' => 11, TurnDispatcher::SAVED_TASK_AGENT => self::AGENT_ID],
            TurnDispatcher::tagSavedTaskRun(['topic' => 'general'], ['saved_task_id' => 11, 'agentId' => (string) self::AGENT_ID]),
        );
        self::assertSame(
            ['topic' => 'general', 'saved_task_id' => 11],
            TurnDispatcher::tagSavedTaskRun(['topic' => 'general'], ['saved_task_id' => 11, 'agentId' => 0]),
        );
    }

    private function processor(bool $agentsOn): MessageProcessor
    {
        $agentConfig = $this->createStub(AgentConfig::class);
        $agentConfig->method('isEnabled')->willReturn($agentsOn);
        $preProcessor = $this->createStub(MessagePreProcessor::class);
        $preProcessor->method('process')->willReturnArgument(0);
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findConversationHistory')->willReturn([]);
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getDefaultModel')->willReturn(null);
        $prompts = $this->createStub(PromptService::class);
        $prompts->method('getPromptWithMetadata')->willReturn(['prompt' => 'Start every answer with the word REPORT.', 'metadata' => []]);
        $router = $this->createStub(InferenceRouter::class);
        $router->method('route')->willReturn(['content' => 'REPORT: all quiet.', 'metadata' => ['provider' => 'test', 'model' => 'test']]);
        // The fixed prompt is the whole point: no sorter runs.
        $classifier = $this->createMock(MessageClassifier::class);
        $classifier->expects(self::never())->method('classify');

        return MessageProcessorFactory::create(
            $messages,
            $this->createStub(SearchResultRepository::class),
            $preProcessor,
            $classifier,
            $router,
            $models,
            $prompts,
            WebSearchGatewayFactory::fromBrave($this->createStub(BraveSearchService::class)),
            $this->createStub(SearchQueryGenerator::class),
            $this->createStub(AttachmentSearchContextResolver::class),
            $this->createStub(UrlContentService::class),
            new NullLogger(),
            $this->createStub(MultitaskRoutingConfig::class),
            $this->createStub(TaskPlanner::class),
            $this->createStub(TaskPlanStore::class),
            $this->createStub(TaskPlanExecutor::class),
            $this->createStub(ConversationSummaryService::class),
            $agentConfig,
        );
    }

    private static function message(): Message
    {
        $message = new Message();
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, 70);
        $message->setUserId(self::OWNER_ID);
        $message->setTrackingId(123);
        $message->setTopic('CHAT');
        $message->setText('Send the morning report');

        return $message;
    }
}
