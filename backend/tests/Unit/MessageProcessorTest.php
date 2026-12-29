<?php

namespace App\Tests\Unit;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Repository\SearchResultRepository;
use App\Service\Agent\AgentConfig;
use App\Service\Exception\StreamCancelledException;
use App\Service\Mcp\ConfluenceLinkedPageRead;
use App\Service\Mcp\ConfluenceLinkedPageReader;
use App\Service\Message\AttachmentSearchContextResolver;
use App\Service\Message\ConversationSummaryService;
use App\Service\Message\Handler\MessageHandlerInterface;
use App\Service\Message\InferenceRouter;
use App\Service\Message\MessageClassifier;
use App\Service\Message\MessagePreProcessor;
use App\Service\Message\MessageProcessor;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Service\Message\RollingSummaryResult;
use App\Service\Message\SearchQueryGenerator;
use App\Service\ModelConfigService;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\TaskPlanExecutor;
use App\Service\Multitask\TaskPlanner;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Prompt\PromptService;
use App\Service\Research\ReadPagesResult;
use App\Service\Research\UrlContentResult;
use App\Service\Research\UrlContentService;
use App\Service\Research\WebResearchService;
use App\Service\Runtime\RuntimeProfile;
use App\Service\Search\BraveSearchService;
use App\Tests\Support\MessageProcessorFactory;
use App\Tests\Support\WebSearchGatewayFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MessageProcessorTest extends TestCase
{
    private MessageRepository&MockObject $messageRepository;
    private SearchResultRepository&MockObject $searchResultRepository;
    private MessagePreProcessor&MockObject $preProcessor;
    private MessageClassifier&MockObject $classifier;
    private InferenceRouter&MockObject $router;
    private ModelConfigService&MockObject $modelConfigService;
    private PromptService&MockObject $promptService;
    private BraveSearchService&MockObject $braveSearchService;
    private SearchQueryGenerator&MockObject $searchQueryGenerator;
    private LoggerInterface&MockObject $logger;
    private ConversationSummaryService&MockObject $conversationSummaryService;
    private MessageProcessor $processor;

    protected function setUp(): void
    {
        $this->messageRepository = $this->createMock(MessageRepository::class);
        $this->searchResultRepository = $this->createMock(SearchResultRepository::class);
        $this->preProcessor = $this->createMock(MessagePreProcessor::class);
        $this->classifier = $this->createMock(MessageClassifier::class);
        $this->router = $this->createMock(InferenceRouter::class);
        $this->modelConfigService = $this->createMock(ModelConfigService::class);
        $this->promptService = $this->createMock(PromptService::class);
        $this->braveSearchService = $this->createMock(BraveSearchService::class);
        $this->searchQueryGenerator = $this->createMock(SearchQueryGenerator::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->conversationSummaryService = $this->createMock(ConversationSummaryService::class);

        $this->processor = MessageProcessorFactory::create(
            $this->messageRepository,
            $this->searchResultRepository,
            $this->preProcessor,
            $this->classifier,
            $this->router,
            $this->modelConfigService,
            $this->promptService,
            WebSearchGatewayFactory::fromBrave($this->braveSearchService),
            $this->searchQueryGenerator,
            $this->createMock(AttachmentSearchContextResolver::class),
            $this->createMock(UrlContentService::class),
            $this->logger,
            $this->createMock(MultitaskRoutingConfig::class),
            $this->createMock(TaskPlanner::class),
            $this->createMock(TaskPlanStore::class),
            $this->createMock(TaskPlanExecutor::class),
            $this->conversationSummaryService,
            $this->createMock(AgentConfig::class),
        );
    }

    public function testProcessCompletesPipeline(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);

        $this->preProcessor
            ->expects($this->once())
            ->method('process')
            ->with($message)
            ->willReturn($message);

        $this->messageRepository
            ->expects($this->once())
            ->method('findConversationHistory')
            ->willReturn([]);

        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $this->classifier
            ->expects($this->once())
            ->method('classify')
            ->willReturn([
                'topic' => 'CHAT',
                'language' => 'en',
                'source' => 'ai_sorting',
            ]);

        $this->router
            ->expects($this->once())
            ->method('route')
            ->willReturn([
                'content' => 'Response',
                'metadata' => ['provider' => 'test', 'model' => 'test'],
            ]);

        $result = $this->processor->process($message);

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('response', $result);
        $this->assertArrayHasKey('classification', $result);
    }

    /**
     * A handler that answered under a different route (MediaGenerationHandler
     * handing a misrouted "audio" turn to the chat answer) reports it via
     * `effective_classification`. The classification returned to the
     * persistence layer must reflect that — otherwise the stored turn is a
     * mediamaker/audio row for a chat answer.
     */
    public function testProcessFoldsEffectiveClassificationReportedByHandler(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $this->classifier->method('classify')->willReturn([
            'topic' => 'mediamaker',
            'intent' => 'image_generation',
            'media_type' => 'audio',
            'language' => 'de',
            'source' => 'ai_sorting',
        ]);

        $this->router->method('route')->willReturn([
            'content' => 'Sefr, yek, do …',
            'metadata' => [
                'provider' => 'test',
                'model' => 'test',
                MessageHandlerInterface::EFFECTIVE_CLASSIFICATION_KEY => [
                    'topic' => 'general',
                    'intent' => 'chat',
                    'media_type' => null,
                    'rerouted_from' => 'mediamaker:audio',
                ],
            ],
        ]);

        $result = $this->processor->process($message);

        $this->assertTrue($result['success']);
        $this->assertSame('general', $result['classification']['topic']);
        $this->assertSame('chat', $result['classification']['intent']);
        $this->assertArrayNotHasKey('media_type', $result['classification']);
        $this->assertSame('mediamaker:audio', $result['classification']['rerouted_from']);
        $this->assertSame('de', $result['classification']['language'], 'untouched keys survive');
    }

    public function testProcessStreamFoldsEffectiveClassificationReportedByHandler(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $this->classifier->method('classify')->willReturn([
            'topic' => 'mediamaker',
            'intent' => 'image_generation',
            'media_type' => 'audio',
            'language' => 'de',
            'source' => 'ai_sorting',
        ]);

        $this->router->method('routeStream')->willReturn([
            'metadata' => [
                MessageHandlerInterface::EFFECTIVE_CLASSIFICATION_KEY => ['topic' => 'general', 'intent' => 'chat', 'media_type' => null],
            ],
        ]);

        $result = $this->processor->processStream($message, static function (string $chunk): void {});

        $this->assertTrue($result['success']);
        $this->assertSame('general', $result['classification']['topic']);
        $this->assertSame('chat', $result['classification']['intent']);
        $this->assertArrayNotHasKey('media_type', $result['classification']);
    }

    public function testProcessCallsStatusCallback(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'CHAT',
            'language' => 'en',
            'source' => 'ai_sorting',
        ]);
        $this->router->method('route')->willReturn([
            'content' => 'Response',
            'metadata' => ['provider' => 'test', 'model' => 'test'],
        ]);

        $statuses = [];
        $callback = function ($status) use (&$statuses): void {
            $statuses[] = $status['status'];
        };

        $this->processor->process($message, [], $callback);

        $this->assertContains('started', $statuses);
        $this->assertContains('preprocessing', $statuses);
        $this->assertContains('classifying', $statuses);
        $this->assertContains('classified', $statuses);
        $this->assertContains('generating', $statuses);
        $this->assertContains('complete', $statuses);
    }

    public function testProcessHandlesProviderException(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'CHAT',
            'language' => 'en',
            'source' => 'ai_sorting',
        ]);

        $exception = new \App\AI\Exception\ProviderException(
            'Model not found',
            'ollama',
            ['install_command' => 'ollama pull llama3']
        );

        $this->router->method('route')->willThrowException($exception);

        $result = $this->processor->process($message);

        $this->assertFalse($result['success']);
        $this->assertEquals('Model not found', $result['error']);
        $this->assertEquals('ollama', $result['provider']);
        $this->assertArrayHasKey('context', $result);
    }

    public function testProcessHandlesGenericException(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(1);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'CHAT',
            'language' => 'en',
            'source' => 'ai_sorting',
        ]);

        $this->router->method('route')->willThrowException(new \Exception('Generic error'));

        $result = $this->processor->process($message);

        $this->assertFalse($result['success']);
        $this->assertEquals('Generic error', $result['error']);
    }

    /**
     * A user cancel must not look like a failure: the cancelled turn is
     * already persisted by /save-cancelled, so a caller that renders errors
     * would show a second cancellation card for the same Stop click.
     */
    public function testProcessStreamReportsUserCancellationAsCancelled(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(1);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'CHAT',
            'language' => 'en',
            'source' => 'ai_sorting',
        ]);

        $this->router->method('routeStream')->willThrowException(
            new StreamCancelledException('Stream cancelled by user')
        );

        $result = $this->processor->processStream($message, function (): void {});

        $this->assertFalse($result['success']);
        $this->assertTrue($result['cancelled']);
        $this->assertSame('Stream cancelled by user', $result['error']);
    }

    public function testProcessStreamCallsStreamCallback(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'CHAT',
            'language' => 'en',
            'source' => 'ai_sorting',
        ]);

        $streamCalled = false;
        $streamCallback = function ($chunk) use (&$streamCalled): void {
            $streamCalled = true;
        };

        $this->router
            ->expects($this->once())
            ->method('routeStream')
            ->with(
                $message,
                $this->anything(),
                $this->anything(),
                $streamCallback,
                $this->anything(),
                $this->anything()
            )
            ->willReturn(['metadata' => ['provider' => 'test', 'model' => 'test']]);

        $result = $this->processor->processStream($message, $streamCallback);

        $this->assertTrue($result['success']);
    }

    public function testProcessStreamPassesOptions(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'CHAT',
            'language' => 'en',
            'source' => 'ai_sorting',
        ]);

        $options = ['reasoning' => true, 'temperature' => 0.5];

        $this->router
            ->expects($this->once())
            ->method('routeStream')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                // Phase 0 instrumentation injects `perf_timer` into options so
                // ChatHandler can mark first-token latency. Verify the original
                // caller-supplied options are preserved alongside it instead of
                // pinning to an exact-match array (which would lock out future
                // additive options like resolved_prompt_data).
                $this->callback(static function (array $passedOptions) use ($options): bool {
                    foreach ($options as $key => $value) {
                        if (!array_key_exists($key, $passedOptions) || $passedOptions[$key] !== $value) {
                            return false;
                        }
                    }

                    return $passedOptions['perf_timer'] instanceof \App\Service\Infrastructure\PerfTimer;
                })
            )
            ->willReturn(['metadata' => ['provider' => 'test', 'model' => 'test']]);

        $this->processor->processStream($message, function (): void {}, null, $options);
    }

    /**
     * Trust-the-model policy: a chat-friendly topic with NO explicit
     * `tool_internet` opinion searches when the classifier voted for it
     * (`web_search=true` from the AI sorter's BWEBSEARCH).
     */
    public function testProcessStreamSearchesWhenClassifierVotesYes(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(98);
        $message->method('getText')->willReturn('Was sind die aktuellen News aus Berlin?');

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        // AI sorter judged this needs live info → BWEBSEARCH=1.
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => true,
        ]);

        $this->promptService
            ->method('getPromptWithMetadata')
            ->willReturn(['metadata' => []]);

        $this->braveSearchService->method('isEnabled')->willReturn(true);
        $this->searchQueryGenerator->method('generate')->willReturn('aktuelle News Berlin');

        $this->braveSearchService
            ->expects($this->once())
            ->method('search')
            ->with(
                'aktuelle News Berlin',
                $this->callback(static function (array $options): bool {
                    return ($options['search_lang'] ?? null) === 'de'
                        && ($options['country'] ?? null) === 'de';
                })
            )
            ->willReturn(['results' => []]);

        $this->router
            ->method('routeStream')
            ->willReturn(['metadata' => ['provider' => 'test', 'model' => 'test']]);

        $this->processor->processStream($message, function (): void {});
    }

    /**
     * Trust-the-model policy: a trivial chat that the classifier did NOT
     * flag for search (no BWEBSEARCH vote — e.g. the fast-path heuristic, or
     * the model voting `false`) must NOT trigger a web search. This is the
     * latency win for simple questions like "wer bist du denn?".
     */
    public function testProcessStreamSkipsSearchWhenClassifierDoesNotVote(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(96);
        $message->method('getText')->willReturn('wer bist du denn?');

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        // Fast-path classification carries no BWEBSEARCH vote.
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'fast_path_heuristic',
            'web_search' => null,
        ]);

        $this->promptService
            ->method('getPromptWithMetadata')
            ->willReturn(['metadata' => []]);

        $this->braveSearchService->method('isEnabled')->willReturn(true);

        $this->braveSearchService
            ->expects($this->never())
            ->method('search');

        $this->router
            ->method('routeStream')
            ->willReturn(['metadata' => ['provider' => 'test', 'model' => 'test']]);

        $this->processor->processStream($message, function (): void {});
    }

    /**
     * Locks down the NON_WEB_SEARCH-topic exclusion: a media-generation
     * topic without an explicit opt-in must NOT trigger search, because
     * the handler does not consume web context.
     */
    public function testProcessStreamSkipsSearchForMediaGenerationTopic(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(97);
        $message->method('getText')->willReturn('Erstelle ein Bild von einem schwarzen Kater');

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $this->classifier->method('classify')->willReturn([
            'topic' => 'mediamaker',
            'language' => 'de',
            'source' => 'ai_sorting',
        ]);

        // No opt-in → NON_WEB_SEARCH gate suppresses search.
        $this->promptService
            ->method('getPromptWithMetadata')
            ->willReturn(['metadata' => []]);

        $this->braveSearchService->method('isEnabled')->willReturn(true);

        $this->braveSearchService
            ->expects($this->never())
            ->method('search');

        $this->router
            ->method('routeStream')
            ->willReturn(['metadata' => ['provider' => 'test', 'model' => 'test']]);

        $this->processor->processStream($message, function (): void {});
    }

    /**
     * A prompt with `tool_internet=true` only ALLOWS web search: when the
     * classifier says the message needs no fresh information, nothing is
     * searched. Older installs stored `true` from a pre-selected checkbox,
     * which turned every "Hi" into a web search.
     */
    public function testProcessStreamDoesNotForceWebSearchFromPromptToolInternetFlag(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(99);
        $message->method('getText')->willReturn('Hi, wie gehts?');

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => false,
        ]);

        $this->promptService
            ->method('getPromptWithMetadata')
            ->willReturn([
                'metadata' => ['tool_internet' => true],
            ]);

        $this->braveSearchService->method('isEnabled')->willReturn(true);
        $this->braveSearchService->expects($this->never())->method('search');

        $this->router
            ->method('routeStream')
            ->willReturn(['metadata' => ['provider' => 'test', 'model' => 'test']]);

        $this->processor->processStream($message, function (): void {});
    }

    /**
     * A plain-language request in the message ("Such im Internet …") forces
     * a search like the chat toggle, even when the classifier voted no.
     */
    public function testProcessStreamSearchesOnExplicitRequestInMessageText(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(99);
        $message->method('getText')->willReturn('Such im Internet nach Eigentumswohnungen in München');

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => false,
        ]);

        $this->promptService->method('getPromptWithMetadata')->willReturn(['metadata' => []]);

        $this->braveSearchService->method('isEnabled')->willReturn(true);
        $this->searchQueryGenerator->method('generate')->willReturn('Eigentumswohnungen München');
        $this->braveSearchService
            ->expects($this->once())
            ->method('search')
            ->willReturnCallback(static fn (string $query): array => ['results' => [], 'query' => $query]);

        $this->router
            ->method('routeStream')
            ->willReturn(['metadata' => ['provider' => 'test', 'model' => 'test']]);

        $this->processor->processStream($message, function (): void {});
    }

    /**
     * Negative gate: when the prompt explicitly disables internet search
     * the streaming pipeline must NOT call BraveSearchService — even if
     * the frontend passed `web_search=true`.
     */
    public function testProcessStreamRespectsPromptToolInternetFalseAsHardDisable(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(100);
        $message->method('getText')->willReturn('Was kostet ein iPhone heute?');

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $this->classifier->method('classify')->willReturn([
            'topic' => 'translate',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => true,
        ]);

        $this->promptService
            ->method('getPromptWithMetadata')
            ->willReturn([
                'metadata' => ['tool_internet' => false],
            ]);

        $this->braveSearchService->method('isEnabled')->willReturn(true);

        $this->braveSearchService
            ->expects($this->never())
            ->method('search');

        $this->router
            ->method('routeStream')
            ->willReturn(['metadata' => ['provider' => 'test', 'model' => 'test']]);

        $this->processor->processStream(
            $message,
            function (): void {},
            null,
            ['web_search' => true],
        );
    }

    /**
     * Triviality veto: an over-eager sorting model that votes BWEBSEARCH=1 on
     * a plain greeting ("Hey, wie gehts?") must NOT trigger a web search.
     * This is the core fix for "every message starts a web search".
     */
    public function testProcessStreamSkipsSearchForTrivialGreetingDespiteVote(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(101);
        $message->method('getText')->willReturn('Hey, wie gehts?');

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        // Over-eager sorter votes to search even on a trivial greeting.
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => true,
        ]);

        $this->promptService
            ->method('getPromptWithMetadata')
            ->willReturn(['metadata' => []]);

        $this->braveSearchService->method('isEnabled')->willReturn(true);

        $this->braveSearchService
            ->expects($this->never())
            ->method('search');

        $this->router
            ->method('routeStream')
            ->willReturn(['metadata' => ['provider' => 'test', 'model' => 'test']]);

        $this->processor->processStream($message, function (): void {});
    }

    /**
     * Explicit per-message request: when the user enables the web-search
     * toggle / uses `/search` (frontend sends `web_search=true`), the pipeline
     * must search even if the classifier did NOT vote for it — and even for a
     * short, otherwise-trivial message.
     */
    public function testProcessStreamForcesSearchOnExplicitUserRequest(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(102);
        $message->method('getText')->willReturn('hallo');

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        // Classifier did NOT vote for search — only the explicit user request
        // can fire it.
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => false,
        ]);

        $this->promptService
            ->method('getPromptWithMetadata')
            ->willReturn(['metadata' => []]);

        $this->braveSearchService->method('isEnabled')->willReturn(true);
        $this->searchQueryGenerator->method('generate')->willReturn('hallo');

        $this->braveSearchService
            ->expects($this->once())
            ->method('search')
            ->willReturn(['results' => []]);

        $this->router
            ->method('routeStream')
            ->willReturn(['metadata' => ['provider' => 'test', 'model' => 'test']]);

        $this->processor->processStream(
            $message,
            function (): void {},
            null,
            ['web_search' => true],
        );
    }

    /**
     * Non-streaming pipeline parity: the legacy `process()` path honours the
     * explicit `force_web_search` option. Even with a `false` classifier vote
     * and an otherwise-trivial message the search must fire — proving the
     * explicit request rule works on both pipelines, not just streaming.
     */
    public function testProcessForcesSearchOnExplicitForceWebSearchOption(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(103);
        $message->method('getText')->willReturn('hallo');

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => false,
        ]);

        $this->promptService
            ->method('getPromptWithMetadata')
            ->willReturn(['metadata' => []]);

        $this->braveSearchService->method('isEnabled')->willReturn(true);
        $this->searchQueryGenerator->method('generate')->willReturn('hallo');

        $this->braveSearchService
            ->expects($this->once())
            ->method('search')
            ->willReturn(['results' => []]);

        $this->router->method('route')->willReturn([
            'content' => 'Response',
            'metadata' => ['provider' => 'test', 'model' => 'test'],
        ]);

        $this->processor->process($message, ['force_web_search' => true]);
    }

    /**
     * Channel parity: the NON-streaming `process()` path (email, MCP, generic
     * webhook) must apply the rolling conversation summary exactly like
     * `processStream()` — condensed summary into options, verbatim tail as the
     * remaining history.
     */
    public function testProcessAppliesRollingSummaryForChatWithPersistedChat(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getId')->willReturn(99);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getChatId')->willReturn(500);
        $message->method('getFile')->willReturn(0);

        $tail = [$this->createMock(Message::class)];

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->expects($this->once())
            ->method('findChatHistory')
            ->with(1, 500, TurnHistoryLoader::HISTORY_MAX_MESSAGES * 8, TurnHistoryLoader::HISTORY_MAX_CHARS * 8, 99)
            ->willReturn([]);
        $this->messageRepository->method('countByChatId')->willReturn(40);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'CHAT',
            'language' => 'en',
            'source' => 'ai_sorting',
        ]);

        $this->conversationSummaryService
            ->expects($this->once())
            ->method('buildRollingContext')
            ->with($this->anything(), 40, 1, 500)
            ->willReturn(new RollingSummaryResult(true, 'CONDENSED OLDER TURNS', $tail, 25));

        $this->router
            ->expects($this->once())
            ->method('route')
            ->with(
                $message,
                $tail,
                $this->anything(),
                $this->anything(),
                $this->callback(static fn (array $options): bool => 'CONDENSED OLDER TURNS' === ($options['conversation_summary'] ?? null)),
            )
            ->willReturn([
                'content' => 'Response',
                'metadata' => ['provider' => 'test', 'model' => 'test'],
            ]);

        $result = $this->processor->process($message);

        $this->assertTrue($result['success']);
    }

    /**
     * The summary step only serves the chat-style path with a persisted chat;
     * legacy trackingId-only messages must not touch the summary service.
     */
    public function testProcessSkipsRollingSummaryWithoutChatId(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getChatId')->willReturn(null);
        $message->method('getFile')->willReturn(0);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'CHAT',
            'language' => 'en',
            'source' => 'ai_sorting',
        ]);

        $this->conversationSummaryService
            ->expects($this->never())
            ->method('buildRollingContext');

        $this->router->method('route')->willReturn([
            'content' => 'Response',
            'metadata' => ['provider' => 'test', 'model' => 'test'],
        ]);

        $this->processor->process($message);
    }

    public function testProcessLoadsConversationHistory(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(456);
        $message->method('getFile')->willReturn(0);

        $this->preProcessor->method('process')->willReturn($message);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $this->messageRepository
            ->expects($this->once())
            ->method('findConversationHistory')
            ->with(1, 456, 10)
            ->willReturn([]);

        $this->classifier->method('classify')->willReturn([
            'topic' => 'CHAT',
            'language' => 'en',
            'source' => 'ai_sorting',
        ]);

        $this->router->method('route')->willReturn([
            'content' => 'Response',
            'metadata' => ['provider' => 'test', 'model' => 'test'],
        ]);

        $this->processor->process($message);
    }

    /**
     * A message that is nothing but a link: the page is read (redirects and
     * interstitials resolved by the research service), its content rides on
     * the classification for the answer model, and the sorter's search vote
     * is dropped — searching for a URL string is useless, the page IS the
     * answer source.
     */
    public function testLinkOnlyMessageIsAnsweredFromTheReadPageInsteadOfSearchingTheUrl(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(77);
        $message->method('getText')->willReturn('https://lnkd.in/p/d_-_Y6Ye');
        $message->method('hasFiles')->willReturn(false);

        $urlContent = $this->createMock(UrlContentService::class);
        $urlContent->method('extractUrls')->willReturn(['https://lnkd.in/p/d_-_Y6Ye']);
        $urlContent->expects($this->never())->method('fetchMultiple');

        $research = $this->createMock(WebResearchService::class);
        $research->method('isUrlReadEnabled')->willReturn(true);
        $research->method('isDeepSearchEnabled')->willReturn(true);
        $page = new UrlContentResult('https://lnkd.in/p/d_-_Y6Ye', 'Article about hydrogen hubs in Hamburg.', 'Hydrogen hubs', 'lnkd.in', true, null, 'https://www.example.com/hydrogen');
        $read = new ReadPagesResult([$page], ['https://lnkd.in/p/d_-_Y6Ye' => 'Article about hydrogen hubs in Hamburg.']);
        $research->expects($this->once())->method('readMentionedUrls')
            ->with(['https://lnkd.in/p/d_-_Y6Ye'], 'https://lnkd.in/p/d_-_Y6Ye', 1)
            ->willReturn($read);
        $research->method('formatMentionedUrlsForPrompt')->willReturn("## Linked Pages\nArticle about hydrogen hubs in Hamburg.");

        $processor = $this->processorWith($urlContent, $research);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'en',
            'source' => 'ai_sorting',
            'web_search' => true,
        ]);
        $this->promptService->method('getPromptWithMetadata')->willReturn(['metadata' => []]);
        $this->braveSearchService->method('isEnabled')->willReturn(true);
        $this->braveSearchService->expects($this->never())->method('search');

        $this->router
            ->expects($this->once())
            ->method('routeStream')
            ->willReturnCallback(function ($msg, $history, $classification) {
                $this->assertStringContainsString('hydrogen hubs', $classification['url_content']);
                $this->assertSame(1, $classification['url_pages_read']);
                $this->assertSame('https://www.example.com/hydrogen', $classification['url_pages'][0]['final_url']);

                return ['metadata' => ['provider' => 'test', 'model' => 'test']];
            });

        $statuses = [];
        $processor->processStream($message, static function (): void {}, static function (array $event) use (&$statuses): void {
            $statuses[] = $event['status'];
        });

        $this->assertNotContains('searching', $statuses);
    }

    /**
     * Issue #2050: when reading the linked pages throws, the failure must be
     * recorded as an explicit zero — generator guards treat a missing value
     * as "no read ran" and would otherwise invent content for the unread URL.
     */
    public function testFailedUrlReadRecordsExplicitZero(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(79);
        $message->method('getText')->willReturn('Lad https://example.com/data.csv und mach ein Diagramm.');
        $message->method('hasFiles')->willReturn(false);

        $urlContent = $this->createMock(UrlContentService::class);
        $urlContent->method('extractUrls')->willReturn(['https://example.com/data.csv']);
        $urlContent->expects($this->never())->method('fetchMultiple');

        $research = $this->createMock(WebResearchService::class);
        $research->method('isUrlReadEnabled')->willReturn(true);
        $research->method('isDeepSearchEnabled')->willReturn(true);
        $research->method('readMentionedUrls')->willThrowException(new \RuntimeException('reader down'));

        $processor = $this->processorWith($urlContent, $research);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => false,
        ]);
        $this->promptService->method('getPromptWithMetadata')->willReturn(['metadata' => []]);
        $this->braveSearchService->method('isEnabled')->willReturn(false);

        $this->router
            ->expects($this->once())
            ->method('routeStream')
            ->willReturnCallback(function ($msg, $history, $classification) {
                $this->assertSame(0, $classification['url_pages_read']);
                $this->assertArrayNotHasKey('url_content', $classification);

                return ['metadata' => ['provider' => 'test', 'model' => 'test']];
            });

        $processor->processStream($message, static function (): void {}, static function (array $event): void {});
    }

    /**
     * A research question: the search runs, and its results are deepened
     * with the read pages before the answer model sees them. The sources
     * are streamed first (fast), the pages-read update follows.
     */
    public function testResearchQuestionSearchesAndReadsTheResultPages(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(78);
        $message->method('getText')->willReturn('Die VAE wollen 40 Mrd. in Deutschland investieren — in welche Sektoren?');
        $message->method('hasFiles')->willReturn(false);

        $urlContent = $this->createMock(UrlContentService::class);
        $urlContent->method('extractUrls')->willReturn([]);

        $rawResults = ['query' => 'VAE 40 Milliarden Deutschland Sektoren', 'results' => [
            ['title' => 'Handelsblatt', 'url' => 'https://www.handelsblatt.com/a', 'description' => 'teaser'],
        ]];
        $deepened = $rawResults + ['pages_read' => 1, 'pages_attempted' => 1];
        $deepened['results'][0]['page_content'] = 'Wasserstoff, Chemie, Häfen, Halbleiter.';
        $deepened['results'][0]['fetched'] = true;

        $research = $this->createMock(WebResearchService::class);
        $research->method('isUrlReadEnabled')->willReturn(true);
        $research->method('isDeepSearchEnabled')->willReturn(true);
        $research->expects($this->once())->method('deepen')
            ->with(
                $this->callback(static fn (array $r): bool => $r['results'] === $rawResults['results'] && $r['query'] === $rawResults['query']),
                'Die VAE wollen 40 Mrd. in Deutschland investieren — in welche Sektoren?',
                1,
                $this->isInstanceOf(\Closure::class),
                3,
            )
            ->willReturn($deepened);

        $processor = $this->processorWith($urlContent, $research);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => true,
            'read_pages' => 3,
        ]);
        $this->promptService->method('getPromptWithMetadata')->willReturn(['metadata' => []]);
        $this->braveSearchService->method('isEnabled')->willReturn(true);
        $this->searchQueryGenerator->method('generate')->willReturn('VAE 40 Milliarden Deutschland Sektoren');
        $this->braveSearchService->method('search')->willReturn($rawResults);

        $this->router
            ->expects($this->once())
            ->method('routeStream')
            ->willReturnCallback(function ($msg, $history, $classification, $chunk, $status, $options) {
                $this->assertSame('Wasserstoff, Chemie, Häfen, Halbleiter.', $options['search_results']['results'][0]['page_content']);
                $this->assertSame(1, $options['search_results']['pages_read']);

                return ['metadata' => ['provider' => 'test', 'model' => 'test']];
            });

        $events = [];
        $processor->processStream($message, static function (): void {}, static function (array $event) use (&$events): void {
            $events[] = [$event['status'], $event['metadata']];
        });

        $statuses = array_column($events, 0);
        $this->assertContains('search_complete', $statuses);
        $this->assertContains('pages_read', $statuses);
        $this->assertLessThan(array_search('pages_read', $statuses, true), array_search('search_complete', $statuses, true));
        $pagesRead = $events[array_search('pages_read', $statuses, true)][1];
        $this->assertSame(1, $pagesRead['pages_read']);
        $this->assertTrue($pagesRead['results'][0]['fetched']);
    }

    public function testResearchQuestionSkipsPageDumpsWhenRouterVotesZero(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(79);
        $message->method('getText')->willReturn('Was ist das aktuelle Wetter in Berlin?');
        $message->method('hasFiles')->willReturn(false);

        $urlContent = $this->createMock(UrlContentService::class);
        $urlContent->method('extractUrls')->willReturn([]);

        $rawResults = ['query' => 'Wetter Berlin', 'results' => [
            ['title' => 'DWD', 'url' => 'https://www.dwd.de/a', 'description' => '18°C'],
        ]];

        $research = $this->createMock(WebResearchService::class);
        $research->method('isUrlReadEnabled')->willReturn(true);
        $research->method('isDeepSearchEnabled')->willReturn(true);
        $research->expects($this->never())->method('deepen');

        $processor = $this->processorWith($urlContent, $research);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => true,
            'read_pages' => 0,
        ]);
        $this->promptService->method('getPromptWithMetadata')->willReturn(['metadata' => []]);
        $this->braveSearchService->method('isEnabled')->willReturn(true);
        $this->searchQueryGenerator->method('generate')->willReturn('Wetter Berlin');
        $this->braveSearchService->method('search')->willReturn($rawResults);

        $this->router
            ->expects($this->once())
            ->method('routeStream')
            ->willReturnCallback(function ($msg, $history, $classification, $chunk, $status, $options) {
                $this->assertArrayNotHasKey('page_content', $options['search_results']['results'][0]);
                $this->assertArrayNotHasKey('pages_read', $options['search_results']);

                return ['metadata' => ['provider' => 'test', 'model' => 'test']];
            });

        $events = [];
        $processor->processStream($message, static function (): void {}, static function (array $event) use (&$events): void {
            $events[] = $event['status'];
        });

        $this->assertContains('search_complete', $events);
        $this->assertNotContains('pages_read', $events);
    }

    /**
     * Non-streaming parity: a pasted Confluence page that the connection
     * already handled (including a failed read) must not fall through to a
     * public web search. The topic allowlist is passed through, and the
     * "Reading…" status is emitted when the reader says it is about to call.
     */
    public function testProcessSkipsPublicSearchWhenConfluenceConnectionHandledThePage(): void
    {
        $page = 'https://deskfiler.atlassian.net/wiki/spaces/TEAM/pages/42/Notes';
        $message = $this->confluenceMessage($page);

        $urlContent = $this->createMock(UrlContentService::class);
        $urlContent->method('extractUrls')->willReturn([$page]);
        $urlContent->expects($this->never())->method('fetchMultiple');

        $research = $this->createMock(WebResearchService::class);
        $research->expects($this->never())->method('readMentionedUrls');

        $reader = $this->createMock(ConfluenceLinkedPageReader::class);
        $reader->expects($this->once())
            ->method('read')
            ->with(
                [$page],
                1,
                [9],
                $this->callback(static fn (mixed $ready): bool => is_callable($ready)),
            )
            ->willReturnCallback(function (array $urls, int $userId, ?array $allowlist, ?callable $onReady) use ($page): ConfluenceLinkedPageRead {
                if (null !== $onReady) {
                    $onReady();
                }

                return new ConfluenceLinkedPageRead([[
                    'url' => $page,
                    'success' => false,
                    'serverName' => 'Jira & Confluence',
                    'text' => 'Could not open the page.',
                ]]);
            });

        $processor = $this->processorWith($urlContent, $research, $reader);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'en',
            'source' => 'ai_sorting',
            'web_search' => true,
            'runtime_profile' => new RuntimeProfile(
                promptId: 1,
                promptTopic: 'general',
                systemPrompt: null,
                modelIds: [],
                ragScopes: [],
                toolFlags: ['tool_mcp' => true, 'mcp_servers' => [9]],
                skillAllow: null,
                skillDeny: null,
                parameters: [],
            ),
        ]);
        $this->promptService->method('getPromptWithMetadata')->willReturn([
            'metadata' => ['tool_mcp' => true, 'mcp_servers' => '1'],
        ]);
        $this->braveSearchService->method('isEnabled')->willReturn(true);
        $this->braveSearchService->expects($this->never())->method('search');
        $this->router->method('route')->willReturn([
            'content' => 'Response',
            'metadata' => ['provider' => 'test', 'model' => 'test'],
        ]);

        $statuses = [];
        $processor->process($message, [], static function (array $event) use (&$statuses): void {
            $statuses[] = $event['status'];
        });

        $this->assertContains('fetching_urls', $statuses);
        $this->assertNotContains('searching', $statuses);
    }

    public function testProcessDoesNotCallConfluenceWhenTheTopicOptsOutOfMcp(): void
    {
        $page = 'https://deskfiler.atlassian.net/wiki/spaces/TEAM/pages/42/Notes';
        $message = $this->confluenceMessage($page);

        $urlContent = $this->createMock(UrlContentService::class);
        $urlContent->method('extractUrls')->willReturn([$page]);

        $research = $this->createMock(WebResearchService::class);
        $research->method('isUrlReadEnabled')->willReturn(false);
        $research->expects($this->never())->method('readMentionedUrls');

        $reader = $this->createMock(ConfluenceLinkedPageReader::class);
        $reader->expects($this->never())->method('read');

        $processor = $this->processorWith($urlContent, $research, $reader);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'en',
            'source' => 'ai_sorting',
            'web_search' => false,
        ]);
        $this->promptService->method('getPromptWithMetadata')->willReturn([
            'metadata' => ['tool_mcp' => false],
        ]);
        $this->braveSearchService->method('isEnabled')->willReturn(false);
        $this->router->method('route')->willReturn([
            'content' => 'Response',
            'metadata' => ['provider' => 'test', 'model' => 'test'],
        ]);

        $processor->process($message);
    }

    private function confluenceMessage(string $page): Message&MockObject
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getId')->willReturn(88);
        $message->method('getText')->willReturn($page);
        $message->method('hasFiles')->willReturn(false);

        return $message;
    }

    private function processorWith(UrlContentService $urlContent, ?WebResearchService $research = null, ?ConfluenceLinkedPageReader $confluence = null): MessageProcessor
    {
        return MessageProcessorFactory::create(
            $this->messageRepository,
            $this->searchResultRepository,
            $this->preProcessor,
            $this->classifier,
            $this->router,
            $this->modelConfigService,
            $this->promptService,
            WebSearchGatewayFactory::fromBrave($this->braveSearchService),
            $this->searchQueryGenerator,
            $this->createMock(AttachmentSearchContextResolver::class),
            $urlContent,
            $this->logger,
            $this->readFromConnectedTools(),
            $this->createMock(TaskPlanner::class),
            $this->createMock(TaskPlanStore::class),
            $this->createMock(TaskPlanExecutor::class),
            $this->conversationSummaryService,
            $this->createMock(AgentConfig::class),
            $research,
            $confluence,
        );
    }

    /** "Read from connected tools" on, every other multitask setting at its default. */
    private function readFromConnectedTools(): MultitaskRoutingConfig
    {
        $routing = $this->createStub(MultitaskRoutingConfig::class);
        $routing->method('isFeatureEnabled')->willReturnCallback(static fn (string $setting, ?int $userId, bool $default): bool => MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED === $setting || $default);

        return $routing;
    }

    public function testSavedTaskPrefetchesMarkdownWrappedUrlWithoutScreenshotFlag(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getText')->willReturn('Check and summarize [the page](https://example.com/news)');
        $message->method('hasFiles')->willReturn(false);

        $urlContent = $this->createMock(UrlContentService::class);
        $urlContent->expects($this->once())
            ->method('extractUrls')
            ->with('Check and summarize [the page](https://example.com/news)')
            ->willReturn(['https://example.com/news']);
        $urlContent->expects($this->once())
            ->method('fetchMultiple')
            ->with(['https://example.com/news'])
            ->willReturn([]);
        $urlContent->expects($this->never())->method('formatForPrompt');

        $processor = MessageProcessorFactory::create(
            $this->messageRepository,
            $this->searchResultRepository,
            $this->preProcessor,
            $this->classifier,
            $this->router,
            $this->modelConfigService,
            $this->promptService,
            WebSearchGatewayFactory::fromBrave($this->braveSearchService),
            $this->searchQueryGenerator,
            $this->createMock(AttachmentSearchContextResolver::class),
            $urlContent,
            $this->logger,
            $this->createMock(MultitaskRoutingConfig::class),
            $this->createMock(TaskPlanner::class),
            $this->createMock(TaskPlanStore::class),
            $this->createMock(TaskPlanExecutor::class),
            $this->conversationSummaryService,
            $this->createMock(AgentConfig::class),
        );

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->expects($this->never())->method('classify');
        $this->promptService->method('getPromptWithMetadata')->willReturn([
            'prompt' => 'saved instruction',
            'metadata' => ['tool_files' => true, 'tool_mcp' => false],
        ]);
        $this->router
            ->expects($this->once())
            ->method('route')
            ->willReturnCallback(function ($msg, $history, $classification) {
                $this->assertSame('saved_task', $classification['source'] ?? null);

                return [
                    'content' => 'Summary',
                    'metadata' => ['provider' => 'test', 'model' => 'test'],
                ];
            });

        $result = $processor->process($message, [
            'fixed_task_prompt' => 'saved-123',
            'saved_task' => true,
        ]);

        $this->assertTrue($result['success']);
    }

    public function testChatSavedTaskRunGoesThroughTheSorterAndCarriesTheTaskId(): void
    {
        // A chat-saved task reruns without a fixed prompt: the AI sorter runs
        // exactly like for the typed turn (web search vote, language, …) and
        // the task id rides on the classification so the executor can replay
        // the pinned steps.
        $message = $this->createMock(Message::class);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getText')->willReturn('Load https://example.com/ and mail me a summary');
        $message->method('hasFiles')->willReturn(false);

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->expects($this->once())->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'de',
            'source' => 'ai_sorting',
            'web_search' => false,
        ]);
        $this->router
            ->expects($this->once())
            ->method('route')
            ->willReturnCallback(function ($msg, $history, $classification) {
                $this->assertSame('ai_sorting', $classification['source'] ?? null);
                $this->assertSame(42, $classification['saved_task_id'] ?? null);

                return [
                    'content' => 'Summary',
                    'metadata' => ['provider' => 'test', 'model' => 'test'],
                ];
            });

        $result = $this->processor->process($message, [
            'saved_task' => true,
            'saved_task_id' => 42,
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(42, $result['classification']['saved_task_id'] ?? null);
    }

    public function testSlashHintSkipsShadowPlanning(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getId')->willReturn(55);
        $message->method('getUserId')->willReturn(1);
        $message->method('getTrackingId')->willReturn(123);
        $message->method('getFile')->willReturn(0);
        $message->method('getText')->willReturn('/pic');
        $message->method('hasFiles')->willReturn(false);

        $multitaskConfig = $this->createMock(MultitaskRoutingConfig::class);
        $multitaskConfig->method('isShadowMode')->willReturn(true);
        $multitaskConfig->method('isRoutingEnabled')->willReturn(false);

        $taskPlanner = $this->createMock(TaskPlanner::class);
        $taskPlanner->expects($this->never())->method('plan');

        $processor = MessageProcessorFactory::create(
            $this->messageRepository,
            $this->searchResultRepository,
            $this->preProcessor,
            $this->classifier,
            $this->router,
            $this->modelConfigService,
            $this->promptService,
            WebSearchGatewayFactory::fromBrave($this->braveSearchService),
            $this->searchQueryGenerator,
            $this->createMock(AttachmentSearchContextResolver::class),
            $this->createMock(UrlContentService::class),
            $this->logger,
            $multitaskConfig,
            $taskPlanner,
            $this->createMock(TaskPlanStore::class),
            $this->createMock(TaskPlanExecutor::class),
            $this->conversationSummaryService,
            $this->createMock(AgentConfig::class),
        );

        $this->preProcessor->method('process')->willReturn($message);
        $this->messageRepository->method('findConversationHistory')->willReturn([]);
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);
        $this->classifier->method('classify')->willReturn([
            'topic' => 'general',
            'language' => 'en',
            'source' => 'tool_command',
            'skip_sorting' => true,
            'slash_hint' => true,
            'slash_command' => 'pic',
        ]);
        $this->router->method('route')->willReturn([
            'content' => 'Write what to create after the command, for example: /pic a dog on the beach',
            'metadata' => ['slash_hint' => true, 'provider' => 'none', 'model' => 'none'],
        ]);

        $result = $processor->process($message);

        $this->assertTrue($result['success']);
    }
}
