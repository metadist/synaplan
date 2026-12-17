<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\AI\Exception\ChatFailureReason;
use App\AI\Exception\NoSpeakableTextException;
use App\AI\Service\AiFacade;
use App\Entity\Connection;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Repository\ConnectionRepository;
use App\Repository\FileRepository;
use App\Repository\SearchResultRepository;
use App\Repository\UserRepository;
use App\Service\Calendar\CalendarEventService;
use App\Service\Connection\PlannerChannelCatalog;
use App\Service\Destination\DestinationRegistry;
use App\Service\Destination\RequestedCalendarDelivery;
use App\Service\File\ConversationFile;
use App\Service\File\ConversationFileCatalog;
use App\Service\File\FileStorageService;
use App\Service\File\UnreadSourceGuard;
use App\Service\Message\ChatErrorPresenter;
use App\Service\Message\ChatErrorView;
use App\Service\Message\Handler\ChatHandler;
use App\Service\Message\Handler\FileAnalysisHandler;
use App\Service\Message\Handler\MediaGenerationHandler;
use App\Service\Message\SearchQueryGenerator;
use App\Service\ModelConfigService;
use App\Service\Multitask\Execution\InputFileText;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Runner\CalendarEventRunner;
use App\Service\Multitask\Execution\Runner\ChatRunner;
use App\Service\Multitask\Execution\Runner\ComposeReplyRunner;
use App\Service\Multitask\Execution\Runner\DocumentGenerationRunner;
use App\Service\Multitask\Execution\Runner\ExtractTextRunner;
use App\Service\Multitask\Execution\Runner\FileAnalysisRunner;
use App\Service\Multitask\Execution\Runner\MediaGenerationRunner;
use App\Service\Multitask\Execution\Runner\Text2SoundRunner;
use App\Service\Multitask\Execution\Runner\WebSearchRunner;
use App\Service\Multitask\Execution\StepApprovalGate;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Prompt\PromptService;
use App\Service\RAG\ChatKnowledgeContextLoader;
use App\Service\RAG\VectorSearchService;
use App\Service\Runtime\RuntimeProfile;
use App\Service\Search\BraveSearchService;
use App\Tests\Support\WebSearchGatewayFactory;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RunnersTest extends TestCase
{
    private function message(string $text = '', string $fileText = ''): Message&MockObject
    {
        $m = $this->createMock(Message::class);
        $m->method('getText')->willReturn($text);
        $m->method('getFileText')->willReturn($fileText);
        $m->method('getLanguage')->willReturn('en');
        $m->method('getUserId')->willReturn(1);
        $m->method('getChatId')->willReturn(null);
        $m->method('getFile')->willReturn(0);
        $m->method('getFilePath')->willReturn('');
        $m->method('getFiles')->willReturn(new ArrayCollection());

        return $m;
    }

    private function messageWithFile(string $text = ''): Message&MockObject
    {
        $m = $this->createMock(Message::class);
        $m->method('getText')->willReturn($text);
        $m->method('getFileText')->willReturn('');
        $m->method('getLanguage')->willReturn('en');
        $m->method('getUserId')->willReturn(1);
        $m->method('getChatId')->willReturn(null);
        $m->method('getFile')->willReturn(1);
        $m->method('getFilePath')->willReturn('01/000/00001/2026/06/cat.png');
        $m->method('getFileType')->willReturn('png');
        $m->method('getFiles')->willReturn(new ArrayCollection());

        return $m;
    }

    private function context(Message $message): NodeContext
    {
        return new NodeContext($message, [], 1, ['language' => 'en']);
    }

    /**
     * Uploads arrive with their text already extracted.
     */
    private function uploadText(): InputFileText
    {
        $fileText = $this->createStub(InputFileText::class);
        $fileText->method('of')->willReturnCallback(static fn (array $descriptor): string => is_string($descriptor['text'] ?? null) ? $descriptor['text'] : '');

        return $fileText;
    }

    public function testExtractTextReadsResolvedFileText(): void
    {
        $ctx = $this->context($this->message());
        $node = new TaskNode('n1', Capability::ExtractText, [], ['files' => '$message.files']);
        // Simulate resolved file with extracted text via a direct input literal.
        $node = new TaskNode('n1', Capability::ExtractText, [], ['files' => [['path' => 'a.pdf', 'type' => 'pdf', 'text' => 'HELLO DOC']]]);

        $result = (new ExtractTextRunner($this->uploadText()))->run($node, $ctx);

        self::assertTrue($result->isSuccessful());
        self::assertSame('HELLO DOC', $result->text);
    }

    public function testExtractTextFallsBackToMessageFileText(): void
    {
        $ctx = $this->context($this->message(fileText: 'LEGACY TEXT'));
        $node = new TaskNode('n1', Capability::ExtractText);

        $result = (new ExtractTextRunner($this->uploadText()))->run($node, $ctx);

        self::assertSame('LEGACY TEXT', $result->text);
    }

    public function testExtractTextFailsWhenNoText(): void
    {
        $result = (new ExtractTextRunner($this->uploadText()))->run(new TaskNode('n1', Capability::ExtractText), $this->context($this->message()));

        self::assertFalse($result->isSuccessful());
        self::assertSame('There was no file to read text from.', $result->error);
    }

    public function testSummarizeCallsModelAndReturnsContent(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(76);
        $modelConfig->method('getProviderForModel')->willReturn('groq');
        $modelConfig->method('getModelName')->willReturn('gpt-oss-120b');

        $captured = null;
        // chatStream(messages, callback, userId, options) streams chunks then returns metadata.
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb) use (&$captured): array {
            $captured = $messages;
            $cb('THE ');
            $cb('SUMMARY');

            return ['provider' => 'groq', 'model' => 'gpt-oss-120b'];
        });

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $this->createMock(PromptService::class), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n2', Capability::Summarize, ['n1'], ['text' => 'long input text']);

        $result = $runner->run($node, $this->context($this->message()));

        self::assertTrue($result->isSuccessful());
        self::assertSame('THE SUMMARY', $result->text);
        // The upstream text reached the model as the user turn.
        self::assertSame('long input text', $captured[1]['content']);
    }

    /**
     * Planner `summarize` nodes must use Text Analytics (ANALYZE), never the
     * leftover hidden SUMMARIZE slot that was seeded to Groq and is not on
     * the AI Models purpose list.
     */
    public function testSummarizeUsesAnalyzeCapabilityNotLegacySummarize(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb): array {
            $cb('THE SUMMARY');

            return ['provider' => 'anthropic', 'model' => 'claude-sonnet-5'];
        });

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->expects(self::once())
            ->method('getDefaultModel')
            ->with('ANALYZE', 1)
            ->willReturn(55);
        $modelConfig->method('getProviderForModel')->with(55)->willReturn('anthropic');
        $modelConfig->method('getModelName')->with(55)->willReturn('claude-sonnet-5');

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $this->createMock(PromptService::class), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n2', Capability::Summarize, ['n1'], ['text' => 'excel contents']);

        $result = $runner->run($node, $this->context($this->message('summarize these spreadsheets')));

        self::assertTrue($result->isSuccessful());
        self::assertSame(55, $result->metadata['model_id'] ?? null);
    }

    /**
     * Regression for issue #1067: structured reasoning chunks (chain-of-thought
     * from thinking models like gpt-oss) must neither be streamed to the task
     * card nor end up in the node output — only the visible answer text counts.
     */
    public function testChatRunnerDropsReasoningChunks(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $modelConfig = $this->createMock(ModelConfigService::class);

        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb): array {
            $cb(['type' => 'reasoning', 'content' => 'The instruction: answer in German, no preamble. ']);
            $cb(['type' => 'content', 'content' => 'Heute wird es ']);
            $cb(['type' => 'content', 'content' => 'sonnig.']);
            $cb(['type' => 'finish', 'finish_reason' => 'stop']);

            return [];
        });

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $this->createMock(PromptService::class), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n2', Capability::Chat, [], ['text' => 'wie wird das Wetter heute?']);

        $context = $this->context($this->message('wie wird das Wetter heute?'));
        $streamed = '';
        $context->setChunkSink(static function (string $nodeId, string $chunk) use (&$streamed): void {
            $streamed .= $chunk;
        });
        $context->beginNode('n2');

        $result = $runner->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertSame('Heute wird es sonnig.', $result->text);
        self::assertSame('Heute wird es sonnig.', $streamed);
        self::assertStringNotContainsString('The instruction', (string) $result->text);
    }

    /**
     * Regression for issue #1069: the DAG path must respect the user's selected
     * chat model (`classification.model_id`) instead of silently falling back to
     * the system default via getDefaultModel().
     */
    public function testChatRunnerHonorsUserSelectedModel(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb): array {
            $cb('Paris');

            return ['provider' => 'ollama', 'model' => 'nemotron-3-nano'];
        });

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('resolveUsableModelId')->willReturnArgument(0);
        // The user explicitly picked a model — the runner must NOT consult the
        // capability/system default at all.
        $modelConfig->expects(self::never())->method('getDefaultModel');
        $modelConfig->expects(self::once())->method('getProviderForModel')->with(999)->willReturn('ollama');
        $modelConfig->expects(self::once())->method('getModelName')->with(999)->willReturn('nemotron-3-nano');

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $this->createMock(PromptService::class), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::Chat, [], ['text' => 'Was ist die Hauptstadt von Frankreich']);

        $context = new NodeContext(
            $this->message('Was ist die Hauptstadt von Frankreich'),
            [],
            1,
            ['language' => 'de', 'model_id' => 999],
        );
        $result = $runner->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertSame(999, $result->metadata['model_id'] ?? null);
    }

    public function testChatRunnerReplacesAModelTheMemberMayNotUse(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb): array {
            $cb('pong');

            return ['provider' => 'groq', 'model' => 'openai/gpt-oss-120b'];
        });

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('resolveUsableModelId')->with(324, 'CHAT', 1)->willReturn(76);
        $modelConfig->expects(self::never())->method('getDefaultModel');
        $modelConfig->method('getProviderForModel')->with(76)->willReturn('groq');
        $modelConfig->method('getModelName')->with(76)->willReturn('openai/gpt-oss-120b');

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $this->createMock(PromptService::class), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::Chat, [], ['text' => 'alpha']);
        $context = new NodeContext(
            $this->message('alpha'),
            [],
            1,
            ['language' => 'en', 'model_id' => 324],
        );

        $result = $runner->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertSame(76, $result->metadata['model_id'] ?? null);
    }

    /**
     * Intermediate chat nodes must load the Task Prompt named in params.topic_id
     * so Saved Tasks actually run the instruction the user saved (E1).
     */
    public function testChatRunnerUsesTopicIdSystemPrompt(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $capturedSystem = null;
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb) use (&$capturedSystem): array {
            $capturedSystem = $messages[0]['content'] ?? null;
            $cb('extracted meetings');

            return [];
        });

        $prompt = $this->createMock(Prompt::class);
        $prompt->method('getPrompt')->willReturn('Extract meeting requests. Ignore newsletters.');

        $promptService = $this->createMock(PromptService::class);
        $promptService->expects(self::once())
            ->method('getPromptWithMetadata')
            ->with('meeting-requests', 1, 'en')
            ->willReturn([
                'prompt' => $prompt,
                'metadata' => ['aiModel' => -1],
            ]);

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(76);
        $modelConfig->method('getProviderForModel')->willReturn('groq');
        $modelConfig->method('getModelName')->willReturn('gpt-oss-120b');

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $promptService, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n2', Capability::Chat, ['n1'], ['text' => 'inbox dump'], ['topic_id' => 'meeting-requests']);

        $result = $runner->run($node, $this->context($this->message('inbox dump')));

        self::assertTrue($result->isSuccessful());
        self::assertIsString($capturedSystem);
        self::assertStringContainsString('Extract meeting requests. Ignore newsletters.', $capturedSystem);
    }

    public function testChatRunnerNamesTheModelThatAnswersInTheSelfAwareBlock(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $capturedSystem = null;
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb) use (&$capturedSystem): array {
            $capturedSystem = $messages[0]['content'] ?? null;
            $cb('I am the Synaplan AI assistant.');

            return [];
        });

        $prompt = $this->createMock(Prompt::class);
        $prompt->method('getPrompt')->willReturn("About Synaplan\n[PLATFORM_CAPABILITIES]");
        $promptService = $this->createMock(PromptService::class);
        $promptService->method('getPromptWithMetadata')->willReturn([
            'prompt' => $prompt,
            'metadata' => ['aiModel' => -1],
        ]);

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('resolveUsableModelId')->willReturnArgument(0);
        $modelConfig->method('getDefaultModel')->willReturn(10);

        $configRepo = $this->createMock(\App\Repository\ConfigRepository::class);
        $configRepo->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => \App\Service\SelfAware\SelfAwareConfig::CONFIG_GROUP === $group ? '1' : null,
        );
        $inventory = $this->createMock(\App\Service\SelfAware\CapabilityInventory::class);
        $inventory->method('build')->willReturn(new \App\Service\SelfAware\CapabilityReport([], '5.0.0', false, false));
        $claude = (new \App\Entity\Model())->setName('Claude Sonnet 4.5')->setService('Anthropic');
        $gpt = (new \App\Entity\Model())->setName('GPT-4o')->setService('OpenAI');
        $models = $this->createMock(\App\Repository\ModelRepository::class);
        $models->method('find')->willReturnCallback(
            static fn (mixed $id): ?\App\Entity\Model => match ((int) $id) {
                10 => $claude,
                20 => $gpt,
                default => null,
            },
        );
        $decorator = new \App\Service\SelfAware\SelfAwarePromptDecorator(
            new \App\Service\SelfAware\SelfAwareConfig($configRepo),
            $inventory,
            new \App\Service\SelfAware\CapabilityReportRenderer(),
            new \App\Service\Knowledge\KnowledgeContextFormatter(),
            $models,
            $modelConfig,
        );

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $promptService, $this->createMock(LoggerInterface::class), $decorator);
        $node = new TaskNode('n1', Capability::Chat, [], ['text' => 'Which model are you?'], ['topic_id' => 'synaplan']);
        $context = new NodeContext($this->message('Which model are you?'), [], 1, ['language' => 'en', 'model_id' => 20]);

        $result = $runner->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertIsString($capturedSystem);
        self::assertStringContainsString('This reply is generated by GPT-4o (OpenAI).', $capturedSystem);
        self::assertStringContainsString('Default model for Chat / General: Claude Sonnet 4.5 (Anthropic).', $capturedSystem);
    }

    public function testChatRunnerFallsBackWhenTopicIdIsUnknown(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $capturedSystem = null;
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb) use (&$capturedSystem): array {
            $capturedSystem = $messages[0]['content'] ?? null;
            $cb('ok');

            return [];
        });

        $promptService = $this->createMock(PromptService::class);
        $promptService->method('getPromptWithMetadata')->willReturn(null);

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(76);
        $modelConfig->method('getProviderForModel')->willReturn('groq');
        $modelConfig->method('getModelName')->willReturn('gpt-oss-120b');

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $promptService, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::Chat, [], ['text' => 'hello'], ['topic_id' => 'does-not-exist']);

        $result = $runner->run($node, $this->context($this->message('hello')));

        self::assertTrue($result->isSuccessful());
        self::assertIsString($capturedSystem);
        self::assertStringContainsString('helpful assistant', $capturedSystem);
        self::assertStringNotContainsString('does-not-exist', $capturedSystem);
    }

    public function testChatAnswerFollowsTheQuestionLanguageNotTheSource(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $capturedSystem = null;
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb) use (&$capturedSystem): array {
            $capturedSystem = $messages[0]['content'] ?? null;
            $cb('ok');

            return [];
        });

        $promptService = $this->createMock(PromptService::class);
        $promptService->method('getPromptWithMetadata')->willReturn(null);
        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(76);
        $modelConfig->method('getProviderForModel')->willReturn('groq');
        $modelConfig->method('getModelName')->willReturn('gpt-oss-120b');

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $promptService, $this->createMock(LoggerInterface::class));
        $question = 'Moin, was steht auf der Metadist GmbH Seite in Notion?';
        $node = new TaskNode('n2', Capability::Chat, ['n1'], ['text' => "Summarize this English page:\nThe workspace for the Metadist group."]);

        $result = $runner->run($node, new NodeContext($this->message($question), [], 1, ['language' => 'de']));

        self::assertTrue($result->isSuccessful());
        self::assertIsString($capturedSystem);
        self::assertStringContainsString('German', $capturedSystem);
        self::assertStringNotContainsString($question, $capturedSystem);
        self::assertStringContainsString('Do not switch to their language.', $capturedSystem);
    }

    public function testChatRunnerUsesTopicPinnedModelWhenUserDidNotSelectOne(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb): array {
            $cb('ok');

            return [];
        });

        $prompt = $this->createMock(Prompt::class);
        $prompt->method('getPrompt')->willReturn('Be brief.');

        $promptService = $this->createMock(PromptService::class);
        $promptService->method('getPromptWithMetadata')->willReturn([
            'prompt' => $prompt,
            'metadata' => ['aiModel' => 42],
        ]);

        $modelConfig = $this->createMock(ModelConfigService::class);
        $modelConfig->method('resolveUsableModelId')->willReturnArgument(0);
        $modelConfig->expects(self::never())->method('getDefaultModel');
        $modelConfig->expects(self::once())->method('getProviderForModel')->with(42)->willReturn('ollama');
        $modelConfig->expects(self::once())->method('getModelName')->with(42)->willReturn('pinned-model');

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $promptService, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::Chat, [], ['text' => 'hello'], ['topic_id' => 'brief']);

        $result = $runner->run($node, $this->context($this->message('hello')));

        self::assertTrue($result->isSuccessful());
        self::assertSame(42, $result->metadata['model_id'] ?? null);
    }

    public function testChatRunnerFailsOnEmptyInput(): void
    {
        $runner = new ChatRunner($this->createMock(AiFacade::class), $this->createMock(ModelConfigService::class), $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $this->createMock(PromptService::class), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::Chat, [], ['text' => '']);

        $result = $runner->run($node, $this->context($this->message()));

        self::assertFalse($result->isSuccessful());
    }

    public function testRagQueryRetrievesKnowledgeBaseContext(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $modelConfig = $this->createMock(ModelConfigService::class);

        $vectorSearch = $this->createMock(VectorSearchService::class);
        $vectorSearch->expects(self::once())
            ->method('semanticSearch')
            ->with('what does our contract say about notice periods?', 1, 'GROUP:legal')
            ->willReturn([
                ['chunk_text' => 'Notice period is 3 months.'],
                ['chunk_text' => 'Termination must be in writing.'],
            ]);

        $capturedSystem = null;
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb) use (&$capturedSystem): array {
            $capturedSystem = $messages[0]['content'];
            $cb('3 months, in writing.');

            return [];
        });

        $runner = new ChatRunner($aiFacade, $modelConfig, $vectorSearch, new \App\Service\Knowledge\KnowledgeContextFormatter(), $this->createMock(PromptService::class), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::RagQuery, [], ['text' => 'what does our contract say about notice periods?']);

        $context = new NodeContext(
            $this->message('what does our contract say about notice periods?'),
            [],
            1,
            ['language' => 'en', 'rag_group_key' => 'GROUP:legal'],
        );
        $result = $runner->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertStringContainsString('Knowledge Base Context', (string) $capturedSystem);
        self::assertStringContainsString('Notice period is 3 months.', (string) $capturedSystem);
        self::assertSame(2, $result->metadata['rag_chunks'] ?? null);
    }

    public function testRagQueryDegradesToPlainAnswerWhenRetrievalFails(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb): array {
            $cb('plain answer');

            return [];
        });

        $vectorSearch = $this->createMock(VectorSearchService::class);
        $vectorSearch->method('semanticSearch')->willThrowException(new \RuntimeException('qdrant down'));

        $runner = new ChatRunner($aiFacade, $this->createMock(ModelConfigService::class), $vectorSearch, new \App\Service\Knowledge\KnowledgeContextFormatter(), $this->createMock(PromptService::class), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::RagQuery, [], ['text' => 'question']);

        $result = $runner->run($node, $this->context($this->message('question')));

        self::assertTrue($result->isSuccessful());
        self::assertSame('plain answer', $result->text);
        self::assertSame(0, $result->metadata['rag_chunks'] ?? null);
    }

    public function testRagQuerySearchesNothingWhenTheAssistantHasNoKnowledge(): void
    {
        $vectorSearch = $this->createMock(VectorSearchService::class);
        $vectorSearch->expects(self::never())->method('semanticSearch');
        $knowledge = $this->createMock(ChatKnowledgeContextLoader::class);
        $knowledge->method('assistantScopes')->willReturn([]);
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb): array {
            $cb('nothing found');

            return [];
        });
        $profile = new RuntimeProfile(
            promptId: 1,
            promptTopic: 'agent:monitor',
            systemPrompt: 'Use only the folders I attached.',
            modelIds: [],
            ragScopes: [],
            toolFlags: ['tool_internet' => true],
            skillAllow: null,
            skillDeny: null,
            parameters: [],
            agentId: 4,
        );
        $runner = new ChatRunner(
            $aiFacade,
            $this->createMock(ModelConfigService::class),
            $vectorSearch,
            new \App\Service\Knowledge\KnowledgeContextFormatter(),
            $this->createMock(PromptService::class),
            $this->createMock(LoggerInterface::class),
            selfAwarePromptDecorator: null,
            platformDocsRetriever: null,
            slashCommandCopy: null,
            knowledge: $knowledge,
        );

        $result = $runner->run(
            new TaskNode('n1', Capability::RagQuery, [], ['text' => 'what is in the folder?']),
            new NodeContext($this->message('what is in the folder?'), [], 1, [
                'language' => 'en',
                'runtime_profile' => $profile,
            ]),
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame(0, $result->metadata['rag_chunks'] ?? null);
    }

    public function testSummarizeKeepsTheTaskContractAndTheAssistantInstructions(): void
    {
        $captured = null;
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $cb) use (&$captured): array {
            $captured = $messages[0]['content'];
            $cb('Friday: 10');

            return [];
        });
        $profile = new RuntimeProfile(
            promptId: 1,
            promptTopic: 'agent:monitor',
            systemPrompt: 'Daily report template: weekday and count.',
            modelIds: [],
            ragScopes: [],
            toolFlags: [],
            skillAllow: null,
            skillDeny: null,
            parameters: [],
            agentId: 4,
        );
        $runner = new ChatRunner(
            $aiFacade,
            $this->createMock(ModelConfigService::class),
            $this->createMock(VectorSearchService::class),
            new \App\Service\Knowledge\KnowledgeContextFormatter(),
            $this->createMock(PromptService::class),
            $this->createMock(LoggerInterface::class),
        );

        $result = $runner->run(
            new TaskNode('n1', Capability::Summarize, [], ['text' => 'ten results']),
            new NodeContext($this->message('ten results'), [], 1, [
                'language' => 'en',
                'runtime_profile' => $profile,
            ]),
        );

        self::assertTrue($result->isSuccessful());
        self::assertStringContainsString('Return ONLY the summary', (string) $captured);
        self::assertStringContainsString('Daily report template: weekday and count.', (string) $captured);
    }

    public function testChatRunnerIsolatesModelFailure(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->method('chatStream')->willThrowException(new \RuntimeException('groq 500'));
        $modelConfig = $this->createMock(ModelConfigService::class);

        $runner = new ChatRunner($aiFacade, $modelConfig, $this->createMock(VectorSearchService::class), new \App\Service\Knowledge\KnowledgeContextFormatter(), $this->createMock(PromptService::class), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n2', Capability::Summarize, [], ['text' => 'input']);

        $result = $runner->run($node, $this->context($this->message()));

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('failed', (string) $result->error);
    }

    public function testText2SoundProducesAudioFile(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->method('synthesize')->willReturn([
            'relativePath' => '1/000/2026/06/tts_x.mp3',
            'provider' => 'piper',
            'model' => 'piper-multi',
        ]);

        $runner = new Text2SoundRunner($aiFacade, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n3', Capability::Text2Sound, ['n2'], ['text' => 'read this aloud'], ['format' => 'mp3']);

        $result = $runner->run($node, $this->context($this->message()));

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->files);
        self::assertSame('audio', $result->files[0]['type']);
        self::assertSame('/api/v1/files/uploads/1/000/2026/06/tts_x.mp3', $result->files[0]['path']);
        self::assertSame('1/000/2026/06/tts_x.mp3', $result->files[0]['local_path']);
        self::assertSame('read this aloud', $result->files[0]['source_text']);
    }

    public function testText2SoundFailsWhenNoText(): void
    {
        $runner = new Text2SoundRunner($this->createMock(AiFacade::class), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n3', Capability::Text2Sound, [], ['text' => '']);

        $result = $runner->run($node, $this->context($this->message()));

        self::assertFalse($result->isSuccessful());
    }

    public function testText2SoundReportsNoTextWhenNothingIsSpeakable(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->method('synthesize')->willThrowException(new NoSpeakableTextException());

        $runner = new Text2SoundRunner($aiFacade, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n3', Capability::Text2Sound, [], ['text' => '<think>plan</think>']);

        $result = $runner->run($node, $this->context($this->message()));

        self::assertFalse($result->isSuccessful());
        self::assertSame('no text to synthesize', $result->error);
    }

    public function testText2SoundTruncatesLongTextBeforeSynthesize(): void
    {
        $longText = str_repeat('Word ', 1500);

        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade
            ->expects(self::once())
            ->method('synthesize')
            ->with(
                $longText,
                'en',
                self::anything(),
                self::callback(static function (array $opts): bool {
                    return 'mp3' === ($opts['format'] ?? null);
                }),
            )
            ->willReturn([
                'relativePath' => '1/000/2026/06/tts_x.mp3',
                'provider' => 'openai',
                'model' => 'tts-1',
            ]);

        $runner = new Text2SoundRunner($aiFacade, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n3', Capability::Text2Sound, ['n2'], ['text' => $longText], ['format' => 'mp3']);

        $result = $runner->run($node, $this->context($this->message()));

        self::assertTrue($result->isSuccessful());
        self::assertLessThanOrEqual(\App\Service\Media\TtsTextSanitizer::MAX_SYNTHESIS_CHARS, mb_strlen((string) $result->files[0]['source_text']));
    }

    public function testText2SoundPassesClassificationLanguage(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade
            ->expects(self::once())
            ->method('synthesize')
            ->with('Hallo Welt', 'de', self::anything(), self::anything())
            ->willReturn([
                'relativePath' => '1/000/2026/06/tts_de.mp3',
                'provider' => 'piper',
                'model' => 'piper-multi',
            ]);

        $runner = new Text2SoundRunner($aiFacade, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n3', Capability::Text2Sound, [], ['text' => 'Hallo Welt'], ['format' => 'mp3']);

        $result = $runner->run($node, new NodeContext($this->message('Hallo Welt'), [], 1, ['language' => 'de']));

        self::assertTrue($result->isSuccessful());
    }

    public function testMediaGenerationRunnerProducesImageFile(): void
    {
        $handler = $this->createMock(MediaGenerationHandler::class);
        $captured = null;
        $handler->method('handle')->willReturnCallback(function ($msg, $thread, $classification) use (&$captured): array {
            $captured = $classification;

            return [
                'content' => '__IMAGE_GENERATED__',
                'metadata' => [
                    'file' => ['path' => '/api/v1/files/uploads/1/000/dog.png', 'type' => 'image'],
                    'local_path' => '1/000/dog.png',
                ],
            ];
        });

        $runner = new MediaGenerationRunner($handler, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::ImageGeneration, [], ['prompt' => 'a happy dog']);

        $result = $runner->run($node, $this->context($this->message('a happy dog')));

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->files);
        self::assertSame('image', $result->files[0]['type']);
        self::assertSame('1/000/dog.png', $result->files[0]['local_path']);
        self::assertSame('tools:pic', $captured['topic']);
        self::assertSame('image', $captured['media_type']);
    }

    public function testMediaGenerationRunnerFailsWhenNoFile(): void
    {
        $handler = $this->createMock(MediaGenerationHandler::class);
        $handler->method('handle')->willReturn(['metadata' => ['error' => 'provider down']]);

        $runner = new MediaGenerationRunner($handler, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::ImageGeneration, [], ['prompt' => 'a dog']);

        $result = $runner->run($node, $this->context($this->message('a dog')));

        self::assertFalse($result->isSuccessful());
    }

    /**
     * An inline image node that gets text instead of a picture must show the
     * localized quote and recovery sentence. metadata.error is the raw
     * English exception and must not become the task-card text.
     */
    public function testMediaGenerationRunnerUsesTheLocalizedTextReply(): void
    {
        $localized = "Google hat kein Bild erstellt, sondern mit Text geantwortet:\n\n> 10\n\n"
            .'Formuliere die Anfrage als Bildanweisung um oder wähle ein anderes Bildmodell.';
        $handler = $this->createStub(MediaGenerationHandler::class);
        $handler->method('handle')->willReturn([
            'content' => $localized,
            'metadata' => [
                'error' => 'Google returned text instead of an image (gemini-3.1-flash-image): "10"',
            ],
        ]);

        $runner = new MediaGenerationRunner($handler, $this->createStub(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::ImageGeneration, [], ['prompt' => 'Wie viele Fenster?']);

        $result = $runner->run($node, $this->context($this->message('Wie viele Fenster?')));

        self::assertFalse($result->isSuccessful());
        self::assertSame($localized, $result->error);
        self::assertStringNotContainsString('returned text instead', (string) $result->error);
    }

    /**
     * Regression: the synthetic message handed to MediaGenerationHandler must
     * carry the inbound message's attachments — the handler detects pic2pic
     * (image edit with a reference image) purely from the files on the message
     * it receives. Dropping them silently degraded "edit this image" to a
     * plain text2pic generation.
     */
    public function testMediaGenerationRunnerForwardsAttachmentsForPic2Pic(): void
    {
        $handler = $this->createMock(MediaGenerationHandler::class);
        $seenMessage = null;
        $handler->method('handle')->willReturnCallback(function (Message $msg) use (&$seenMessage): array {
            $seenMessage = $msg;

            return [
                'content' => 'edited!',
                'metadata' => [
                    'file' => ['path' => '/api/v1/files/uploads/1/000/cat-hat.png', 'type' => 'image'],
                    'local_path' => '1/000/cat-hat.png',
                ],
            ];
        });

        $runner = new MediaGenerationRunner($handler, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::ImageGeneration, [], ['prompt' => 'put a hat on this cat']);

        $result = $runner->run($node, $this->context($this->messageWithFile('put a hat on this cat')));

        self::assertTrue($result->isSuccessful());
        self::assertInstanceOf(Message::class, $seenMessage);
        self::assertSame(1, $seenMessage->getFile());
        self::assertSame('01/000/00001/2026/06/cat.png', $seenMessage->getFilePath());
        self::assertSame('png', $seenMessage->getFileType());
    }

    /**
     * Regression for issue #1146: a multitask media node is billed by the
     * provider, so the runner must ask MediaGenerationHandler to record the
     * IMAGES/VIDEOS/AUDIOS usage itself (record_media_usage). Without it the DAG
     * path bypassed the user's cost budget.
     */
    public function testMediaGenerationRunnerEnablesMediaUsageRecording(): void
    {
        $handler = $this->createMock(MediaGenerationHandler::class);
        $capturedOptions = null;
        $handler->method('handle')->willReturnCallback(
            function ($msg, $thread, $classification, $progress, $options) use (&$capturedOptions): array {
                $capturedOptions = $options;

                return [
                    'content' => '__IMAGE_GENERATED__',
                    'metadata' => [
                        'file' => ['path' => '/api/v1/files/uploads/1/000/dog.png', 'type' => 'image'],
                        'local_path' => '1/000/dog.png',
                    ],
                ];
            }
        );

        $runner = new MediaGenerationRunner($handler, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::ImageGeneration, [], ['prompt' => 'a happy dog']);

        $result = $runner->run($node, $this->context($this->message('a happy dog')));

        self::assertTrue($result->isSuccessful());
        self::assertIsArray($capturedOptions);
        self::assertTrue($capturedOptions['record_media_usage'] ?? false);
    }

    public function testASavedTaskRenderStaysInlineAndKeepsTheTurn(): void
    {
        $handler = $this->createMock(MediaGenerationHandler::class);
        $capturedOptions = null;
        $handler->method('handle')->willReturnCallback(
            function ($msg, $thread, $classification, $progress, $options) use (&$capturedOptions): array {
                $capturedOptions = $options;

                return [
                    'content' => '__IMAGE_GENERATED__',
                    'metadata' => [
                        'file' => ['path' => '/api/v1/files/uploads/1/000/dog.png', 'type' => 'image'],
                    ],
                ];
            }
        );

        $runner = new MediaGenerationRunner($handler, $this->createStub(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::ImageGeneration, [], ['prompt' => 'a cat']);
        $context = new NodeContext($this->message('a cat'), [], 1, ['language' => 'en', 'model_id' => 41], [
            'saved_task' => true,
            'runtime_profile' => ['instructions' => 'be brief'],
        ]);

        $runner->run($node, $context);

        self::assertIsArray($capturedOptions);
        self::assertTrue($capturedOptions['force_inline_media'] ?? false);
        self::assertSame(41, $capturedOptions['plan_resume']['classification']['model_id'] ?? null);
        self::assertSame(['instructions' => 'be brief'], $capturedOptions['plan_resume']['runtime_profile'] ?? null);
    }

    public function testAnIncognitoPlanRendersItsFileAsIncognito(): void
    {
        $captured = [];
        $handler = $this->createStub(MediaGenerationHandler::class);
        $handler->method('handle')->willReturnCallback(
            function ($msg, $thread, $classification, $progress, $options) use (&$captured): array {
                $captured[] = $options['incognito'] ?? null;

                return ['content' => '__IMAGE_GENERATED__', 'metadata' => ['file' => ['path' => '/api/v1/files/uploads/1/000/dog.png', 'type' => 'image']]];
            }
        );
        $runner = new MediaGenerationRunner($handler, $this->createStub(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::ImageGeneration, [], ['prompt' => 'a cat and save it to my Nextcloud']);

        $runner->run($node, new NodeContext($this->message('a cat'), [], 1, ['language' => 'en'], ['incognito' => true, 'force_inline_media' => true]));
        $runner->run($node, new NodeContext($this->message('a cat'), [], 1, ['language' => 'en'], []));

        // Incognito keeps the file ephemeral and out of every folder.
        self::assertSame([true, false], $captured);
    }

    public function testMediaGenerationRunnerReturnsRunningWhenHandlerDetachedAsyncJob(): void
    {
        $handler = $this->createMock(MediaGenerationHandler::class);
        $handler->method('handle')->willReturn([
            'metadata' => [
                'media_type' => 'video',
                'media_job' => [
                    'job_id' => 'abc123',
                    'type' => 'video',
                    'state' => 'running',
                ],
            ],
        ]);

        $runner = new MediaGenerationRunner($handler, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n2', Capability::VideoGeneration, [], ['prompt' => 'surfing cat']);

        $result = $runner->run($node, $this->context($this->message('make a video')));

        self::assertTrue($result->isRunning());
        self::assertSame('abc123', $result->metadata['media_job']['job_id'] ?? null);
    }

    /**
     * Regression for issue #1144: when a media node depends on an upstream node's
     * file output (e.g. inputs.image = "$n1.file"), the runner must lift the
     * resolved file path into reference_image_paths so MediaGenerationHandler can
     * run IMG2VID / PIC2PIC instead of silently degrading to TEXT2VID / TEXT2PIC.
     */
    public function testMediaGenerationRunnerForwardsUpstreamFileAsReference(): void
    {
        $handler = $this->createMock(MediaGenerationHandler::class);
        $capturedOptions = null;
        $handler->method('handle')->willReturnCallback(
            function ($msg, $thread, $classification, $progress, $options) use (&$capturedOptions): array {
                $capturedOptions = $options;

                return [
                    'content' => 'Generated video',
                    'metadata' => [
                        'file' => ['path' => '/api/v1/files/uploads/1/000/dog.mp4', 'type' => 'video'],
                        'local_path' => '1/000/dog.mp4',
                    ],
                ];
            }
        );

        $ctx = $this->context($this->message('animate this'));
        // Upstream image node output (NodeResult file descriptor), referenced via $n1.file.
        $ctx->setResult('n1', NodeResult::ok(null, [[
            'path' => '/api/v1/files/uploads/1/000/dog.png',
            'type' => 'image',
            'local_path' => '1/000/dog.png',
        ]]));

        $runner = new MediaGenerationRunner($handler, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n2', Capability::VideoGeneration, ['n1'], [
            'prompt' => 'animate this',
            'image' => '$n1.file',
        ]);

        $result = $runner->run($node, $ctx);

        self::assertTrue($result->isSuccessful());
        self::assertIsArray($capturedOptions);
        self::assertContains('1/000/dog.png', $capturedOptions['reference_image_paths'] ?? []);
    }

    public function testMediaGenerationRunnerForwardsFollowUpInputMode(): void
    {
        $handler = $this->createMock(MediaGenerationHandler::class);
        $capturedClassification = null;
        $handler->method('handle')->willReturnCallback(
            function ($msg, $thread, $classification) use (&$capturedClassification): array {
                $capturedClassification = $classification;

                return [
                    'content' => 'Generated image',
                    'metadata' => [
                        'file' => ['path' => '/api/v1/files/uploads/1/000/birds.png', 'type' => 'image'],
                        'local_path' => '1/000/birds.png',
                    ],
                ];
            }
        );

        $runner = new MediaGenerationRunner($handler, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::ImageGeneration, [], [
            'prompt' => 'Den zweiten Vogel auch fliegend',
        ], [
            'input_mode' => 'reference_images',
        ]);

        $result = $runner->run($node, $this->context($this->message('lass den vogel fliegen')));

        self::assertTrue($result->isSuccessful());
        self::assertSame('reference_images', $capturedClassification['input_mode'] ?? null);
        self::assertSame('image', $capturedClassification['media_type'] ?? null);
    }

    private function calendarRunner(): CalendarEventRunner
    {
        $storage = $this->createMock(FileStorageService::class);
        $storage->method('storeRawContent')->willReturn([
            'success' => true,
            'path' => '1/000/2026/06/meeting.ics',
            'size' => 123,
            'mime' => 'text/calendar',
            'error' => null,
        ]);

        return new CalendarEventRunner(
            new CalendarEventService(),
            $storage,
            $this->inertCalendarDelivery(),
            $this->usersWithoutProfile(),
            $this->createMock(LoggerInterface::class),
        );
    }

    /**
     * No stored profile timezone — the runner falls back to the planner zone.
     */
    private function usersWithoutProfile(): UserRepository&MockObject
    {
        $users = $this->createMock(UserRepository::class);
        $users->method('find')->willReturn(null);

        return $users;
    }

    /**
     * A real (final readonly) delivery service with empty collaborators — the
     * tests never set `params.channel`, so it is never invoked.
     */
    private function inertCalendarDelivery(): RequestedCalendarDelivery
    {
        return new RequestedCalendarDelivery(
            $this->createMock(ConnectionRepository::class),
            new DestinationRegistry([]),
            new PlannerChannelCatalog($this->createMock(ConnectionRepository::class)),
            $this->createMock(LoggerInterface::class),
        );
    }

    /**
     * Regression: the planner routinely emits the event fields under `inputs`
     * (not `params`) — the runner must still build the invite instead of
     * failing with "missing start time".
     */
    public function testCalendarEventReadsFieldsFromInputs(): void
    {
        $node = new TaskNode('n1', Capability::CalendarEvent, [], [
            'title' => 'Meeting with Sanam',
            'start' => '2026-06-10T09:00:00',
            'timezone' => 'Europe/Berlin',
            'duration_minutes' => 60,
            'attendees' => ['Sanam'],
        ]);

        $result = $this->calendarRunner()->run($node, $this->context($this->message('Meeting with Sanam tomorrow at 09:00')));

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->files);
        self::assertSame('1/000/2026/06/meeting.ics', $result->files[0]['local_path']);
        self::assertSame('Meeting with Sanam', $result->metadata['calendar_event']['title'] ?? null);
    }

    public function testCalendarEventReadsFieldsFromParams(): void
    {
        $node = new TaskNode('n1', Capability::CalendarEvent, [], [], [
            'title' => 'Sync',
            'start' => '2026-06-10T15:00:00',
            'timezone' => 'Europe/Berlin',
        ]);

        $result = $this->calendarRunner()->run($node, $this->context($this->message('Sync tomorrow at 15:00')));

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->files);
    }

    public function testCalendarEventPausesForApprovalAndDoesNotStore(): void
    {
        $storage = $this->createMock(FileStorageService::class);
        $storage->expects(self::never())->method('storeRawContent');

        $gate = $this->createMock(StepApprovalGate::class);
        $gate->expects(self::once())
            ->method('consult')
            ->with(
                self::anything(),
                self::anything(),
                'skill:calendar_event',
                self::callback(static function (array $args): bool {
                    return isset($args['title'], $args['start'], $args['end'], $args['timezone'], $args['channel'])
                        && array_key_exists('location', $args)
                        && array_key_exists('description', $args)
                        && array_key_exists('attendees', $args)
                        && array_key_exists('organizer_email', $args);
                }),
            )
            ->willReturn(NodeResult::waitingApproval(5, ['title' => 'Sync']));

        $runner = new CalendarEventRunner(
            new CalendarEventService(),
            $storage,
            $this->inertCalendarDelivery(),
            $this->usersWithoutProfile(),
            $this->createMock(LoggerInterface::class),
            approvalGate: $gate,
        );

        $node = new TaskNode('n1', Capability::CalendarEvent, [], [], [
            'title' => 'Sync',
            'start' => '2026-06-10T15:00:00',
            'timezone' => 'Europe/Berlin',
        ]);

        $result = $runner->run($node, $this->context($this->message('Sync tomorrow at 15:00')));

        self::assertTrue($result->isWaitingApproval());
        self::assertSame(5, $result->metadata['approval_id']);
    }

    /**
     * Phase M step M6: `params.channel` naming a calendar channel delivers the
     * event into that connected calendar (here: an m365 connection's
     * "outlook" channel via the `m365_calendar` provider) — and the .ics stays
     * attached to the reply as the download fallback.
     */
    public function testCalendarEventWithChannelParamDeliversIntoTheConnectedCalendar(): void
    {
        $uploadDir = sys_get_temp_dir().'/calrunner_'.uniqid();
        mkdir($uploadDir.'/1/000', 0777, true);

        try {
            $storage = $this->createMock(FileStorageService::class);
            $storage->method('storeRawContent')->willReturnCallback(
                static function (string $content, int $userId, string $filename) use ($uploadDir): array {
                    $relative = '1/000/'.$filename;
                    file_put_contents($uploadDir.'/'.$relative, $content);

                    return ['success' => true, 'path' => $relative, 'size' => strlen($content), 'mime' => 'text/calendar'];
                }
            );

            $m365 = new Connection(1, Connection::TYPE_M365, 'ada@contoso.com');
            $m365->setConfig(['channel' => 'm365', 'channel_calendar' => 'outlook']);
            $m365->setScopes(['Calendars.ReadWrite']);
            (new \ReflectionProperty(Connection::class, 'id'))->setValue($m365, 3);

            $connections = $this->createMock(ConnectionRepository::class);
            $connections->method('findByOwner')->willReturn([$m365]);
            $connections->method('findByIdAndOwner')->willReturn($m365);

            $provider = new class implements \App\Service\Destination\DestinationProvider {
                /** @var array<string, mixed>|null */
                public ?array $lastParams = null;

                public function id(): string
                {
                    return 'm365_calendar';
                }

                public function send(\App\Service\Destination\ShareableFile $file, array $params): \App\Service\Destination\DestinationResult
                {
                    $this->lastParams = $params;

                    return \App\Service\Destination\DestinationResult::success('1', [
                        'created' => '1',
                        'skipped' => '0',
                        'webLink' => 'https://outlook.office.com/evt',
                    ]);
                }
            };

            $runner = new CalendarEventRunner(
                new CalendarEventService(),
                $storage,
                new RequestedCalendarDelivery(
                    $connections,
                    new DestinationRegistry([$provider]),
                    new PlannerChannelCatalog($connections),
                    $this->createMock(LoggerInterface::class),
                ),
                $this->usersWithoutProfile(),
                $this->createMock(LoggerInterface::class),
                uploadDir: $uploadDir,
            );

            $node = new TaskNode('n1', Capability::CalendarEvent, [], [], [
                'title' => 'Marketing Strategy',
                'start' => '2026-06-10T10:00:00',
                'timezone' => 'Europe/Berlin',
                'channel' => 'outlook',
            ]);

            $result = $runner->run($node, $this->context($this->message(
                'Create a meeting reminder for tomorrow at 10:00 and put it into my Outlook'
            )));

            self::assertTrue($result->isSuccessful(), (string) $result->error);
            self::assertCount(1, $result->files, 'the .ics download stays attached');
            self::assertStringContainsString('to Outlook', (string) $result->text);
            self::assertStringContainsString('https://outlook.office.com/evt', (string) $result->text);
            self::assertTrue($result->metadata['calendar_delivery']['ok'] ?? false);
            self::assertSame('outlook', $result->metadata['calendar_delivery']['channel'] ?? null);
            self::assertSame(3, $provider->lastParams['connection_id'] ?? null);
        } finally {
            array_map('unlink', glob($uploadDir.'/1/000/*') ?: []);
            @rmdir($uploadDir.'/1/000');
            @rmdir($uploadDir.'/1');
            @rmdir($uploadDir);
        }
    }

    /**
     * A failed calendar delivery must degrade to the .ics download with an
     * honest note — never sink the node.
     */
    public function testCalendarEventWithUnknownChannelDegradesToTheDownload(): void
    {
        $uploadDir = sys_get_temp_dir().'/calrunner_'.uniqid();
        mkdir($uploadDir.'/1/000', 0777, true);

        try {
            $storage = $this->createMock(FileStorageService::class);
            $storage->method('storeRawContent')->willReturnCallback(
                static function (string $content, int $userId, string $filename) use ($uploadDir): array {
                    $relative = '1/000/'.$filename;
                    file_put_contents($uploadDir.'/'.$relative, $content);

                    return ['success' => true, 'path' => $relative, 'size' => strlen($content), 'mime' => 'text/calendar'];
                }
            );

            $runner = new CalendarEventRunner(
                new CalendarEventService(),
                $storage,
                $this->inertCalendarDelivery(),
                $this->usersWithoutProfile(),
                $this->createMock(LoggerInterface::class),
                uploadDir: $uploadDir,
            );

            $node = new TaskNode('n1', Capability::CalendarEvent, [], [], [
                'title' => 'Sync',
                'start' => '2026-06-10T15:00:00',
                'timezone' => 'Europe/Berlin',
                'channel' => 'invented',
            ]);

            $result = $runner->run($node, $this->context($this->message('Sync tomorrow at 15:00')));

            self::assertTrue($result->isSuccessful(), 'delivery failure must not sink the node');
            self::assertCount(1, $result->files);
            self::assertStringContainsString('no calendar with this name', (string) $result->text);
            self::assertFalse($result->metadata['calendar_delivery']['ok'] ?? true);
        } finally {
            array_map('unlink', glob($uploadDir.'/1/000/*') ?: []);
            @rmdir($uploadDir.'/1/000');
            @rmdir($uploadDir.'/1');
            @rmdir($uploadDir);
        }
    }

    /**
     * Issue #1891: when the planner omitted params.channel but the user asked
     * to put the event in a calendar, deliver into the connected calendar.
     */
    public function testCalendarEventWithoutChannelStillDeliversWhenUserAsked(): void
    {
        $uploadDir = sys_get_temp_dir().'/calrunner_'.uniqid();
        mkdir($uploadDir.'/1/000', 0777, true);

        try {
            $storage = $this->createMock(FileStorageService::class);
            $storage->method('storeRawContent')->willReturnCallback(
                static function (string $content, int $userId, string $filename) use ($uploadDir): array {
                    $relative = '1/000/'.$filename;
                    file_put_contents($uploadDir.'/'.$relative, $content);

                    return ['success' => true, 'path' => $relative, 'size' => strlen($content), 'mime' => 'text/calendar'];
                }
            );

            $caldav = new Connection(1, 'caldav', 'personal');
            $caldav->setStatus(Connection::STATUS_CONNECTED);
            $caldav->setConfig(['channel' => 'calendar']);
            (new \ReflectionProperty(Connection::class, 'id'))->setValue($caldav, 9);

            $connections = $this->createMock(ConnectionRepository::class);
            $connections->method('findByOwner')->willReturn([$caldav]);
            $connections->method('findByIdAndOwner')->willReturn($caldav);

            $provider = new class implements \App\Service\Destination\DestinationProvider {
                /** @var array<string, mixed>|null */
                public ?array $lastParams = null;

                public function id(): string
                {
                    return 'caldav';
                }

                public function send(\App\Service\Destination\ShareableFile $file, array $params): \App\Service\Destination\DestinationResult
                {
                    $this->lastParams = $params;

                    return \App\Service\Destination\DestinationResult::success('1', [
                        'created' => '1',
                        'skipped' => '0',
                    ]);
                }
            };

            $runner = new CalendarEventRunner(
                new CalendarEventService(),
                $storage,
                new RequestedCalendarDelivery(
                    $connections,
                    new DestinationRegistry([$provider]),
                    new PlannerChannelCatalog($connections),
                    $this->createMock(LoggerInterface::class),
                ),
                $this->usersWithoutProfile(),
                $this->createMock(LoggerInterface::class),
                uploadDir: $uploadDir,
            );

            $node = new TaskNode('n1', Capability::CalendarEvent, [], [], [
                'title' => 'Nextcloud Test',
                'start' => '2026-09-15T09:00:00',
                'timezone' => 'Europe/Berlin',
            ]);

            $result = $runner->run($node, $this->context($this->message(
                'Create a meeting reminder called Nextcloud Test for tomorrow at 9:00 and put it in my calendar'
            )));

            self::assertTrue($result->isSuccessful(), (string) $result->error);
            self::assertCount(1, $result->files);
            self::assertStringContainsString('to your calendar', (string) $result->text);
            self::assertTrue($result->metadata['calendar_delivery']['ok'] ?? false);
            self::assertSame('calendar', $result->metadata['calendar_delivery']['channel'] ?? null);
            self::assertSame(9, $provider->lastParams['connection_id'] ?? null);
        } finally {
            array_map('unlink', glob($uploadDir.'/1/000/*') ?: []);
            @rmdir($uploadDir.'/1/000');
            @rmdir($uploadDir.'/1');
            @rmdir($uploadDir);
        }
    }

    /**
     * Issue #1891: the same phrasing with no calendar connected must still
     * attach the .ics and say the event was not added.
     */
    public function testCalendarEventWithoutChannelSaysSoWhenNoCalendarIsConnected(): void
    {
        $uploadDir = sys_get_temp_dir().'/calrunner_'.uniqid();
        mkdir($uploadDir.'/1/000', 0777, true);

        try {
            $storage = $this->createMock(FileStorageService::class);
            $storage->method('storeRawContent')->willReturnCallback(
                static function (string $content, int $userId, string $filename) use ($uploadDir): array {
                    $relative = '1/000/'.$filename;
                    file_put_contents($uploadDir.'/'.$relative, $content);

                    return ['success' => true, 'path' => $relative, 'size' => strlen($content), 'mime' => 'text/calendar'];
                }
            );

            $runner = new CalendarEventRunner(
                new CalendarEventService(),
                $storage,
                $this->inertCalendarDelivery(),
                $this->usersWithoutProfile(),
                $this->createMock(LoggerInterface::class),
                uploadDir: $uploadDir,
            );

            $node = new TaskNode('n1', Capability::CalendarEvent, [], [], [
                'title' => 'Nextcloud Test',
                'start' => '2026-09-15T09:00:00',
                'timezone' => 'Europe/Berlin',
            ]);

            $result = $runner->run($node, $this->context($this->message(
                'Create a meeting reminder called Nextcloud Test for tomorrow at 9:00 and put it in my calendar'
            )));

            self::assertTrue($result->isSuccessful());
            self::assertCount(1, $result->files);
            self::assertStringContainsString('was not added to a calendar', (string) $result->text);
            self::assertStringContainsString('Apps → Microsoft 365', (string) $result->text);
            self::assertFalse($result->metadata['calendar_delivery']['ok'] ?? true);
        } finally {
            array_map('unlink', glob($uploadDir.'/1/000/*') ?: []);
            @rmdir($uploadDir.'/1/000');
            @rmdir($uploadDir.'/1');
            @rmdir($uploadDir);
        }
    }

    /**
     * A plain "create an invite" request without a put-in-calendar ask must
     * stay silent on delivery — only the .ics is attached.
     */
    public function testCalendarEventWithoutChannelStaysSilentWhenUserDidNotAsk(): void
    {
        $node = new TaskNode('n1', Capability::CalendarEvent, [], [], [
            'title' => 'Sync',
            'start' => '2026-06-10T15:00:00',
            'timezone' => 'Europe/Berlin',
        ]);

        $result = $this->calendarRunner()->run(
            $node,
            $this->context($this->message('Create a meeting reminder called Sync for tomorrow at 15:00')),
        );

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->files);
        self::assertArrayNotHasKey('calendar_delivery', $result->metadata);
        self::assertStringNotContainsString('was not added', (string) $result->text);
    }

    public function testCalendarEventParamsWinOverInputs(): void
    {
        $node = new TaskNode('n1', Capability::CalendarEvent, [], [
            'title' => 'From inputs',
        ], [
            'title' => 'From params',
            'start' => '2026-06-10T09:00:00',
            'timezone' => 'Europe/Berlin',
        ]);

        $result = $this->calendarRunner()->run($node, $this->context($this->message('From params tomorrow at 09:00')));

        self::assertTrue($result->isSuccessful());
        self::assertSame('From params', $result->metadata['calendar_event']['title'] ?? null);
    }

    public function testCalendarEventAsksWhenTheUserNamedNoClockTime(): void
    {
        $node = new TaskNode('n1', Capability::CalendarEvent, [], [], [
            'title' => 'Bahnfahrt',
            'start' => '2026-11-06T09:00:00',
            'timezone' => 'Europe/Berlin',
        ]);

        $result = $this->calendarRunner()->run(
            $node,
            $this->context($this->message('stelle mir einen termin für eine bahnfahrt morgen in meinen kalender')),
        );

        self::assertTrue($result->isSuccessful());
        self::assertCount(0, $result->files);
        self::assertSame('missing_clock_time', $result->metadata['calendar_event']['reason'] ?? null);
        self::assertStringContainsString('Uhrzeit', (string) $result->text);
        self::assertStringNotContainsString('09:00', (string) $result->text);
    }

    public function testCalendarEventConfirmsInTheUtteranceLanguage(): void
    {
        $node = new TaskNode('n1', Capability::CalendarEvent, [], [], [
            'title' => 'Bahnfahrt',
            'start' => '2026-11-06T15:00:00',
            'timezone' => 'Europe/Berlin',
        ]);

        $result = $this->calendarRunner()->run(
            $node,
            $this->context($this->message('stelle mir einen termin für eine bahnfahrt morgen um 15 Uhr')),
        );

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->files);
        self::assertStringContainsString('Kalendereintrag', (string) $result->text);
        self::assertStringContainsString('Bahnfahrt', (string) $result->text);
        self::assertStringContainsString('15:00 Uhr', (string) $result->text);
        self::assertStringContainsString('eine Stunde', (string) $result->text);
        self::assertStringNotContainsString('I added', (string) $result->text);
    }

    public function testCalendarEventFailsWhenStartMissingEverywhere(): void
    {
        $node = new TaskNode('n1', Capability::CalendarEvent, [], ['title' => 'No time']);

        $result = $this->calendarRunner()->run($node, $this->context($this->message('Meeting tomorrow at 15:00')));

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('missing start time', (string) $result->error);
    }

    public function testDocumentGenerationLiftsGeneratedFileFromHandler(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $captured = null;
        $handler->method('handle')->willReturnCallback(function ($msg, $thread, $classification) use (&$captured): array {
            $captured = $classification;

            return [
                'content' => '__FILE_GENERATED__:WM_Spielplan.docx',
                'metadata' => [
                    'generated_file' => [
                        'id' => 9,
                        'filename' => 'WM_Spielplan.docx',
                        'path' => '01/000/00001/2026/06/WM_Spielplan_1.docx',
                        'size' => 7400,
                        'type' => 'docx',
                    ],
                ],
            ];
        });

        $runner = new DocumentGenerationRunner($handler, $this->createMock(LoggerInterface::class), $this->createMock(UnreadSourceGuard::class));
        $node = new TaskNode('n1', Capability::DocumentGeneration, [], ['text' => 'Create a docx with a table']);

        $result = $runner->run($node, $this->context($this->message('Create a docx with a table')));

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->files);
        self::assertSame('document', $result->files[0]['type']);
        self::assertSame('/api/v1/files/uploads/01/000/00001/2026/06/WM_Spielplan_1.docx', $result->files[0]['path']);
        self::assertSame('01/000/00001/2026/06/WM_Spielplan_1.docx', $result->files[0]['local_path']);
        // ChatHandler must be steered to the officemaker file-generation prompt.
        self::assertSame('officemaker', $captured['topic']);
        self::assertSame('document_generation', $captured['intent']);
    }

    public function testDocumentGenerationKeepsOfficemakerAndPassesAssistantInstructions(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $text = null;
        $classification = null;
        $handler->method('handle')->willReturnCallback(function ($msg, $thread, $class) use (&$text, &$classification): array {
            $text = $msg->getText();
            $classification = $class;

            return ['metadata' => ['generated_file' => ['filename' => 'report.txt', 'path' => '01/report.txt']]];
        });
        $profile = new RuntimeProfile(
            promptId: 1,
            promptTopic: 'agent:monitor',
            systemPrompt: 'Daily report template: weekday and count.',
            modelIds: [],
            ragScopes: [],
            toolFlags: [],
            skillAllow: null,
            skillDeny: null,
            parameters: [],
            agentId: 4,
        );

        $result = (new DocumentGenerationRunner($handler, $this->createMock(LoggerInterface::class), $this->createMock(UnreadSourceGuard::class)))->run(
            new TaskNode('n1', Capability::DocumentGeneration, [], ['prompt' => 'save my daily report as report.txt']),
            new NodeContext($this->message('save my daily report as report.txt'), [], 1, [
                'language' => 'en',
                'runtime_profile' => $profile,
            ]),
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame('officemaker', $classification['topic']);
        self::assertStringContainsString('Daily report template: weekday and count.', (string) $text);
        self::assertStringContainsString('file envelope only', (string) $text);
    }

    public function testDocumentGenerationBoundsRecoveryToThePlan(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $text = null;
        $options = null;
        $handler->method('handle')->willReturnCallback(function ($msg, $thread, $classification, $progress, $opts) use (&$text, &$options): array {
            $text = $msg->getText();
            $options = $opts;

            return ['metadata' => ['generated_file' => ['filename' => 'document.docx', 'path' => '01/document.docx']]];
        });
        $plan = "Create a Word document containing the following German text:\n# Reiseplan\n\n".str_repeat('Flug nach Rio und weiter nach Nova Odessa. ', 8);
        $profile = new RuntimeProfile(
            promptId: 1,
            promptTopic: 'agent:monitor',
            systemPrompt: 'Daily report template: weekday and count.',
            modelIds: [],
            ragScopes: [],
            toolFlags: [],
            skillAllow: null,
            skillDeny: null,
            parameters: [],
            agentId: 4,
        );

        $result = (new DocumentGenerationRunner($handler, $this->createMock(LoggerInterface::class), $this->createMock(UnreadSourceGuard::class)))->run(
            new TaskNode('n1', Capability::DocumentGeneration, [], ['prompt' => $plan]),
            new NodeContext($this->message('put the plan into a Word document'), [], 1, [
                'language' => 'en',
                'runtime_profile' => $profile,
            ]),
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame($plan, $options['document_body'] ?? null);
        self::assertStringContainsString('The file MUST be a .docx file', (string) $text);
        self::assertStringContainsString('file envelope only', (string) $text);
        self::assertStringNotContainsString('The file MUST', (string) $options['document_body']);
        self::assertStringNotContainsString('file envelope only', (string) $options['document_body']);
    }

    /**
     * #1382: the picture an upstream image node just rendered must reach the
     * officemaker prompt, otherwise the document node can only guess a marker.
     */
    public function testDocumentGenerationForwardsUpstreamImagesToTheHandler(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $options = null;
        $handler->method('handle')->willReturnCallback(function ($msg, $thread, $classification, $progress, $opts) use (&$options): array {
            $options = $opts;

            return ['metadata' => ['generated_file' => ['filename' => 'letter.docx', 'path' => '01/000/00001/2026/07/letter.docx']]];
        });

        $context = $this->context($this->message('write a letter with the photo'));
        $context->setResult('n1', NodeResult::ok('image', [[
            'path' => '/api/v1/files/uploads/01/000/00001/2026/07/photo.jpg',
            'type' => 'image',
            'local_path' => '01/000/00001/2026/07/photo.jpg',
        ]]));

        $node = new TaskNode('n1x', Capability::DocumentGeneration, ['n1'], ['prompt' => 'write a letter with the photo']);
        $result = (new DocumentGenerationRunner($handler, $this->createMock(LoggerInterface::class), $this->createMock(UnreadSourceGuard::class)))->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertSame(['01/000/00001/2026/07/photo.jpg'], $options['document_images']);
    }

    public function testDocumentGenerationIgnoresNonImageUpstreamFiles(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $options = null;
        $handler->method('handle')->willReturnCallback(function ($msg, $thread, $classification, $progress, $opts) use (&$options): array {
            $options = $opts;

            return ['metadata' => ['generated_file' => ['filename' => 'summary.docx', 'path' => '01/000/00001/2026/07/summary.docx']]];
        });

        $context = $this->context($this->message('summarize the audio in a docx'));
        $context->setResult('n1', NodeResult::ok('audio', [[
            'path' => '/api/v1/files/uploads/01/000/00001/2026/07/voice.mp3',
            'type' => 'audio',
            'local_path' => '01/000/00001/2026/07/voice.mp3',
        ]]));

        $node = new TaskNode('n2', Capability::DocumentGeneration, ['n1'], ['prompt' => 'summarize the audio']);
        (new DocumentGenerationRunner($handler, $this->createMock(LoggerInterface::class), $this->createMock(UnreadSourceGuard::class)))->run($node, $context);

        self::assertArrayNotHasKey('document_images', (array) $options);
    }

    public function testDocumentGenerationFailsWhenNoFileProduced(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $handler->method('handle')->willReturn(['content' => '__FILE_GENERATION_FAILED__', 'metadata' => ['error' => 'llm error']]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())
            ->method('warning')
            ->with('DocumentGenerationRunner: node produced no file', [
                'node_id' => 'n1',
                'metadata_error' => 'llm error',
                'metadata_keys' => ['error'],
            ]);

        $runner = new DocumentGenerationRunner($handler, $logger, $this->createMock(UnreadSourceGuard::class));
        $node = new TaskNode('n1', Capability::DocumentGeneration, [], ['text' => 'make a doc']);

        $result = $runner->run($node, $this->context($this->message('make a doc')));

        self::assertFalse($result->isSuccessful());
        self::assertSame('I could not create the document: the AI model did not return a usable file. Please try again.', $result->error);
        self::assertStringNotContainsString('llm error', (string) $result->error);
    }

    /**
     * Issue #2050: when the unread-source guard refuses, the node ends
     * honestly — no handler call, no file, one sentence.
     */
    public function testDocumentGenerationRefusesUnreadSourceUrl(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $handler->expects(self::never())->method('handle');

        $guard = $this->createMock(UnreadSourceGuard::class);
        $guard->method('refusalFor')->willReturn('REFUSAL');

        $message = $this->message('Lad https://example.com/data.csv und mach ein Diagramm.');
        $context = new NodeContext($message, [], 1, ['language' => 'de', 'url_pages_read' => 0]);

        $runner = new DocumentGenerationRunner($handler, $this->createMock(LoggerInterface::class), $guard);
        $node = new TaskNode('n1', Capability::DocumentGeneration, [], ['text' => 'chart from url']);

        $result = $runner->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertCount(0, $result->files);
        self::assertSame('REFUSAL', $result->text);
        self::assertFalse($result->metadata['document_generation']['created'] ?? true);
        self::assertSame('source_unread', $result->metadata['document_generation']['reason'] ?? null);
    }

    public function testDocumentGenerationProceedsWhenGuardAllows(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $handler->expects(self::once())->method('handle')->willReturn([
            'metadata' => ['generated_file' => ['filename' => 'chart.xlsx', 'path' => '01/000/00001/2026/07/chart.xlsx']],
        ]);

        $guard = $this->createMock(UnreadSourceGuard::class);
        $guard->method('refusalFor')->willReturn(null);

        $message = $this->message('Lad https://example.com/data.csv und mach ein Diagramm.');
        $context = new NodeContext($message, [], 1, ['language' => 'de', 'url_pages_read' => 1]);

        $runner = new DocumentGenerationRunner($handler, $this->createMock(LoggerInterface::class), $guard);
        $node = new TaskNode('n1', Capability::DocumentGeneration, [], ['text' => 'chart from url']);

        $result = $runner->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertCount(1, $result->files);
    }

    public function testWebSearchReturnsFormattedResults(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->method('search')->willReturn(['query' => 'mars news', 'results' => [['title' => 'X']], 'query_metadata' => ['total' => 1]]);
        $brave->method('formatResultsForAI')->willReturn('Web Search Results for: "mars news"');

        $queryGen = $this->createMock(SearchQueryGenerator::class);
        $queryGen->method('generate')->willReturn('mars news');

        $runner = new WebSearchRunner($queryGen, WebSearchGatewayFactory::fromBrave($brave), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::WebSearch, [], ['query' => 'latest mars news']);

        $result = $runner->run($node, $this->context($this->message('latest mars news')));

        self::assertTrue($result->isSuccessful());
        self::assertStringContainsString('Web Search Results', (string) $result->text);
        self::assertTrue($result->metadata['web_search'] ?? false);
        self::assertSame('mars news', $result->metadata['query'] ?? null);
    }

    public function testWebSearchFailsWhenDisabled(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(false);

        $runner = new WebSearchRunner($this->createMock(SearchQueryGenerator::class), WebSearchGatewayFactory::fromBrave($brave), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::WebSearch, [], ['query' => 'anything']);

        $result = $runner->run($node, $this->context($this->message('anything')));

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('not configured', (string) $result->error);
    }

    public function testWebSearchRefusesWhenTheAssistantDisabledInternet(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->expects(self::never())->method('search');
        $runner = new WebSearchRunner($this->createMock(SearchQueryGenerator::class), WebSearchGatewayFactory::fromBrave($brave), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::WebSearch, [], ['query' => 'synaplan']);
        $profile = new RuntimeProfile(
            promptId: 1,
            promptTopic: 'agent:monitor',
            systemPrompt: 'Count mentions.',
            modelIds: [],
            ragScopes: [],
            toolFlags: ['tool_internet' => false],
            skillAllow: null,
            skillDeny: null,
            parameters: [],
            agentId: 4,
        );

        $result = $runner->run($node, new NodeContext($this->message('search'), [], 1, [
            'language' => 'en',
            'runtime_profile' => $profile,
        ]));

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('not allowed to search', (string) $result->error);
    }

    public function testWebSearchReusesPrefetchedResultsForWholeMessageQuery(): void
    {
        $preFetched = ['query' => 'mars news', 'results' => [['title' => 'X']]];

        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->expects(self::never())->method('search');
        $brave->method('formatResultsForAI')->with($preFetched)->willReturn('Web Search Results for: "mars news"');

        $queryGen = $this->createMock(SearchQueryGenerator::class);
        $queryGen->expects(self::never())->method('generate');

        $runner = new WebSearchRunner($queryGen, WebSearchGatewayFactory::fromBrave($brave), $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::WebSearch, [], ['query' => '$message.text']);

        $context = new NodeContext(
            $this->message('latest mars news'),
            [],
            1,
            ['language' => 'en'],
            ['search_results' => $preFetched],
        );
        $result = $runner->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertTrue($result->metadata['reused_prefetched'] ?? false);
        self::assertSame($preFetched, $result->metadata['search_results'] ?? null);
    }

    public function testWebSearchRunsFreshForPlannerNarrowedQuery(): void
    {
        $preFetched = ['query' => 'mars news', 'results' => [['title' => 'X']]];

        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->expects(self::once())->method('search')->willReturn(['query' => 'rover landing', 'results' => [['title' => 'Y']]]);
        $brave->method('formatResultsForAI')->willReturn('Web Search Results for: "rover landing"');

        $queryGen = $this->createMock(SearchQueryGenerator::class);
        $queryGen->method('generate')->willReturn('rover landing');

        $runner = new WebSearchRunner($queryGen, WebSearchGatewayFactory::fromBrave($brave), $this->createMock(LoggerInterface::class));
        // Planner narrowed this node to a sub-aspect of the request.
        $node = new TaskNode('n1', Capability::WebSearch, [], ['query' => 'only the rover landing part']);

        $context = new NodeContext(
            $this->message('rover landing news plus weather forecast'),
            [],
            1,
            ['language' => 'en'],
            ['search_results' => $preFetched],
        );
        $result = $runner->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertArrayNotHasKey('reused_prefetched', $result->metadata);
    }

    public function testWebSearchPersistsFreshResultsViaRepository(): void
    {
        $rawResults = ['query' => 'AI breakthrough', 'results' => [['title' => 'X', 'url' => 'https://x.com']]];

        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->method('search')->willReturn($rawResults);
        $brave->method('formatResultsForAI')->willReturn('formatted');

        $queryGen = $this->createMock(SearchQueryGenerator::class);
        $queryGen->method('generate')->willReturn('AI breakthrough');

        $repo = $this->createMock(SearchResultRepository::class);
        $repo->expects(self::once())->method('saveSearchResults');

        $runner = new WebSearchRunner($queryGen, WebSearchGatewayFactory::fromBrave($brave), $this->createMock(LoggerInterface::class), $repo);
        $node = new TaskNode('n1', Capability::WebSearch, [], ['query' => 'AI breakthrough']);

        $result = $runner->run($node, $this->context($this->message('AI breakthrough')));

        self::assertTrue($result->isSuccessful());
    }

    public function testWebSearchDoesNotPersistWhenReusing(): void
    {
        $preFetched = ['query' => 'AI breakthrough', 'results' => [['title' => 'X']]];

        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->expects(self::never())->method('search');
        $brave->method('formatResultsForAI')->willReturn('formatted');

        $queryGen = $this->createMock(SearchQueryGenerator::class);
        $queryGen->expects(self::never())->method('generate');

        $repo = $this->createMock(SearchResultRepository::class);
        $repo->expects(self::never())->method('saveSearchResults');

        $runner = new WebSearchRunner($queryGen, WebSearchGatewayFactory::fromBrave($brave), $this->createMock(LoggerInterface::class), $repo);
        $node = new TaskNode('n1', Capability::WebSearch, [], ['query' => '$message.text']);

        $context = new NodeContext(
            $this->message('AI breakthrough'),
            [],
            1,
            ['language' => 'en'],
            ['search_results' => $preFetched],
        );
        $result = $runner->run($node, $context);

        self::assertTrue($result->isSuccessful());
        self::assertTrue($result->metadata['reused_prefetched'] ?? false);
    }

    public function testFileAnalysisAnswersAboutAttachment(): void
    {
        $handler = $this->createMock(FileAnalysisHandler::class);
        $captured = null;
        $handler->method('handle')->willReturnCallback(function ($msg, $thread, $classification) use (&$captured): array {
            $captured = $classification;

            return ['content' => 'The image shows a cat.', 'metadata' => ['analysis_type' => 'vision']];
        });

        $runner = new FileAnalysisRunner($handler, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::FileAnalysis, [], ['prompt' => 'What is in this image?']);

        $result = $runner->run($node, $this->context($this->messageWithFile('What is in this image?')));

        self::assertTrue($result->isSuccessful());
        self::assertSame('The image shows a cat.', $result->text);
        self::assertSame('analyzefile', $captured['topic']);
        self::assertSame('file_analysis', $captured['intent']);
    }

    /**
     * Regression for issue #1080: when the planner chains
     * image_generation → file_analysis (the file to analyze is produced by an
     * upstream node, referenced as `$n1.file`), the runner must lift that
     * generated file onto the synthetic message instead of failing with
     * "no file to analyze".
     */
    public function testFileAnalysisUsesUpstreamGeneratedFile(): void
    {
        $handler = $this->createMock(FileAnalysisHandler::class);
        $seenMessage = null;
        $handler->method('handle')->willReturnCallback(function (Message $msg) use (&$seenMessage): array {
            $seenMessage = $msg;

            return ['content' => 'The image shows a cat on the moon.', 'metadata' => ['analysis_type' => 'vision']];
        });

        $runner = new FileAnalysisRunner($handler, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n2', Capability::FileAnalysis, ['n1'], [
            'prompt' => 'Describe the generated image',
            'file' => '$n1.file',
        ]);

        $ctx = $this->context($this->message('generate an image then describe it'));
        $ctx->setResult('n1', NodeResult::ok(null, [[
            'path' => '/api/v1/files/uploads/1/000/cat.png',
            'type' => 'image',
            'local_path' => '1/000/cat.png',
        ]]));

        $result = $runner->run($node, $ctx);

        self::assertTrue($result->isSuccessful());
        self::assertSame('The image shows a cat on the moon.', $result->text);
        self::assertInstanceOf(Message::class, $seenMessage);
        self::assertSame('1/000/cat.png', $seenMessage->getFilePath());
        self::assertSame('png', $seenMessage->getFileType());
    }

    public function testFileAnalysisFailsWithoutAttachment(): void
    {
        $handler = $this->createMock(FileAnalysisHandler::class);
        $handler->expects(self::never())->method('handle');

        $runner = new FileAnalysisRunner($handler, $this->createMock(LoggerInterface::class));
        $node = new TaskNode('n1', Capability::FileAnalysis, [], ['prompt' => 'describe it']);

        $result = $runner->run($node, $this->context($this->message('describe it')));

        self::assertFalse($result->isSuccessful());
        self::assertStringContainsString('no file', (string) $result->error);
    }

    /**
     * Issue #1074 residual: a throwing handler must surface the presented
     * reason on the card, never the raw exception message.
     */
    public function testFileAnalysisPresentsHandlerFailureWithoutRawMessage(): void
    {
        $handler = $this->createMock(FileAnalysisHandler::class);
        $handler->method('handle')->willThrowException(new \RuntimeException('context_length_exceeded: too many tokens'));

        $presenter = $this->createMock(ChatErrorPresenter::class);
        $presenter->method('present')->willReturn(new ChatErrorView(
            ChatFailureReason::ContextLengthExceeded,
            'That document is too large to analyse.',
            null,
            false,
            'context_length_exceeded: too many tokens',
        ));

        $runner = new FileAnalysisRunner(
            $handler,
            $this->createMock(LoggerInterface::class),
            errorPresenter: $presenter,
        );
        $node = new TaskNode('n1', Capability::FileAnalysis, [], ['prompt' => 'summarize it']);

        $result = $runner->run($node, $this->context($this->messageWithFile('summarize it')));

        self::assertFalse($result->isSuccessful());
        self::assertSame('That document is too large to analyse.', $result->error);
    }

    public function testFileAnalysisFallsBackToConversationDocument(): void
    {
        $file = (new File())
            ->setUserId(1)
            ->setFilePath('brief.pdf')
            ->setFileType('pdf')
            ->setFileName('brief.pdf')
            ->setFileSize(12)
            ->setFileMime('application/pdf')
            ->setFileText('The brief says hello.')
            ->setStatus('processed');
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 42);

        $entry = new ConversationFile(
            'file:42',
            'brief.pdf',
            ConversationFile::CATEGORY_DOCUMENT,
            ConversationFile::ORIGIN_UPLOADED,
            '/tmp/brief.pdf',
            'brief.pdf',
            42,
            100,
            'IN',
            'The brief says hello.',
        );

        $catalog = $this->createMock(ConversationFileCatalog::class);
        $catalog->expects(self::once())
            ->method('build')
            ->willReturnCallback(function (Message $message, array $thread, array $extra, ?string $category, bool $requireOnDisk) use ($entry): array {
                self::assertSame(42, $message->getChatId());
                self::assertSame([], $thread);
                self::assertSame([], $extra);
                self::assertNull($category);
                self::assertFalse($requireOnDisk);

                return [$entry];
            });
        $catalog->method('analyzableForFollowUp')->willReturn([$entry]);

        $files = $this->createMock(FileRepository::class);
        $files->expects(self::once())->method('find')->with(42)->willReturn($file);

        $seenMessage = null;
        $handler = $this->createMock(FileAnalysisHandler::class);
        $handler->method('handle')->willReturnCallback(function (Message $msg) use (&$seenMessage): array {
            $seenMessage = $msg;

            return ['content' => 'The brief says hello.', 'metadata' => ['analysis_type' => 'document']];
        });

        $runner = new FileAnalysisRunner(
            $handler,
            $this->createMock(LoggerInterface::class),
            $catalog,
            $files,
        );
        $node = new TaskNode('n1', Capability::FileAnalysis, [], ['prompt' => 'was steht im brief?']);
        $inbound = (new Message())->setUserId(1)->setChatId(42)->setText('was steht im brief?')->setLanguage('de')->setDirection('IN');

        $result = $runner->run($node, $this->context($inbound));

        self::assertTrue($result->isSuccessful());
        self::assertInstanceOf(Message::class, $seenMessage);
        self::assertSame(42, $seenMessage->getChatId());
        self::assertTrue($seenMessage->getFiles()->contains($file));
    }

    public function testComposeReplyGathersTextAndAttachments(): void
    {
        $ctx = $this->context($this->message());
        $ctx->setResult('n2', NodeResult::ok('final summary'));
        $ctx->setResult('n3', NodeResult::ok(null, [['path' => '/api/v1/files/uploads/x.mp3', 'type' => 'audio']]));

        $node = new TaskNode('n4', Capability::ComposeReply, ['n2', 'n3'], [
            'text' => '$n2.text',
            'attachments' => ['$n3.file'],
        ]);

        $result = (new ComposeReplyRunner())->run($node, $ctx);

        self::assertSame('final summary', $result->text);
        self::assertCount(1, $result->files);
        self::assertSame('audio', $result->files[0]['type']);
    }
}
