<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Chat;

use App\AI\Service\AiFacade;
use App\AI\StructuredOutput\StructuredOutputConfig;
use App\AI\ToolCalling\ToolCallingCapability;
use App\AI\ToolCalling\ToolCallingTranslator;
use App\AI\ToolCalling\ToolCallParser;
use App\Entity\Message;
use App\Entity\User;
use App\Message\ExtractMemoriesCommand;
use App\Repository\ConfigRepository;
use App\Repository\MessageDigestRepository;
use App\Repository\MessageRepository;
use App\Repository\ModelRepository;
use App\Repository\OtherChatTailRepository;
use App\Repository\PromptRepository;
use App\Repository\UserRepository;
use App\Service\Digest\DigestSearchService;
use App\Service\Digest\MessageDigestConfig;
use App\Service\Feedback\FeedbackConfigService;
use App\Service\File\ConversationFileCatalog;
use App\Service\File\DocumentGeneratorService;
use App\Service\File\DocumentImageCatalog;
use App\Service\File\DocumentImageReferenceResolver;
use App\Service\File\GeneratedImageVisionFlag;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\Memory\MemoryExtractionDispatcher;
use App\Service\Memory\UserMemoryService;
use App\Service\Message\Capability\SystemCapabilityRegistry;
use App\Service\Message\Handler\ChatHandler;
use App\Service\Message\PerfPipelineFlag;
use App\Service\Message\Routing\RoutingToolset;
use App\Service\ModelConfigService;
use App\Service\Project\ProjectMemoryWall;
use App\Service\Prompt\ChatPromptBlocks;
use App\Service\Prompt\PromptService;
use App\Service\Prompt\TimeContextBuilder;
use App\Service\RAG\VectorSearchService;
use App\Service\RateLimitService;
use App\Service\VectorSearch\QdrantClientInterface;
use App\Service\Vision\VisionModelResolver;
use App\Tests\Support\ChatHandlerFactory;
use App\Tests\Support\ProjectWallStub;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * #3370: memories change after the answer, in a separate step, and a delete
 * waits for the person. A turn that queues the memory job tells the model
 * so, also when no memory was loaded for it; a turn that queues none says
 * nothing about it. Only the web chat confirms a delete in the chat,
 * streamed or not, so only there does the model point to that confirmation.
 */
final class ChatMemoryChangeNoteTest extends TestCase
{
    private const USER_ID = 7;

    /** @var list<array<int, array<string, mixed>>> */
    private array $modelRequests = [];

    /** @var list<?ExtractMemoriesCommand> */
    private array $queued = [];

    public function testTheStreamedWebChatPointsAForgetRequestToTheConfirmation(): void
    {
        $this->handler(withMemory: true)->handleStream($this->prompt('WEB'), [], self::classification(), static function (): void {
        });

        $system = $this->lastSystemPrompt();
        self::assertStringContainsString(ChatPromptBlocks::memoryChangeNote(true), $system);
        self::assertStringContainsString('Synaplan asks them to confirm', $system);
        self::assertStringNotContainsString('under Memories in the Synaplan web app', $system);
        self::assertCount(1, array_filter($this->queued), 'the turn that carries the note queues the memory job');
    }

    public function testTheNoteIsThereWhenNoMemoryWasLoaded(): void
    {
        $this->handler(withMemory: false)->handleStream($this->prompt('WEB'), [], self::classification(), static function (): void {
        });

        self::assertStringContainsString(ChatPromptBlocks::memoryChangeNote(true), $this->lastSystemPrompt());
        self::assertCount(1, array_filter($this->queued));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bufferedChannels(): iterable
    {
        yield 'email' => ['EMAIL'];
        yield 'telegram' => ['TELEGRAM'];
        yield 'whatsapp' => ['WHATSAPP'];
    }

    #[DataProvider('bufferedChannels')]
    public function testABufferedChannelPointsAForgetRequestToMemoriesInTheWebApp(string $channel): void
    {
        $this->handler(withMemory: true)->handle($this->prompt($channel), [], self::classification());

        $system = $this->lastSystemPrompt();
        self::assertStringContainsString(ChatPromptBlocks::memoryChangeNote(false), $system);
        self::assertStringContainsString('under Memories in the Synaplan web app', $system);
        self::assertStringNotContainsString('Synaplan asks them to confirm', $system);
        self::assertCount(1, array_filter($this->queued));
    }

    public function testABufferedWebTurnPointsToTheConfirmationToo(): void
    {
        $this->handler(withMemory: true)->handle($this->prompt('WEB'), [], self::classification());

        self::assertStringContainsString(ChatPromptBlocks::memoryChangeNote(true), $this->lastSystemPrompt());
        self::assertCount(1, array_filter($this->queued));
    }

    public function testAStreamedWhatsAppTurnPointsToMemoriesInTheWebApp(): void
    {
        $this->handler(withMemory: true)->handleStream($this->prompt('WHATSAPP'), [], self::classification(), static function (): void {
        });

        $system = $this->lastSystemPrompt();
        self::assertStringContainsString(ChatPromptBlocks::memoryChangeNote(false), $system);
        self::assertStringNotContainsString('Synaplan asks them to confirm', $system);
        self::assertCount(1, array_filter($this->queued));
    }

    public function testALiveVoiceQuestionPointsToMemoriesInTheWebApp(): void
    {
        $this->handler(withMemory: true)->handle($this->prompt('WEB'), [], self::classification(), null, ['source' => 'live_voice']);

        self::assertStringContainsString(ChatPromptBlocks::memoryChangeNote(false), $this->lastSystemPrompt());
    }

    /**
     * A document the live voice asks for keeps its full length, so the turn
     * is not short spoken output. It still has no confirmation dialog.
     */
    public function testALiveVoiceDocumentRequestPointsToMemoriesInTheWebApp(): void
    {
        $classification = ['topic' => 'officemaker', 'language' => 'en'];
        $this->handler(withMemory: true)->handle($this->prompt('WEB'), [], $classification, null, ['source' => 'live_voice']);

        $system = $this->lastSystemPrompt();
        self::assertStringContainsString(ChatPromptBlocks::memoryChangeNote(false), $system);
        self::assertStringNotContainsString('Synaplan asks them to confirm', $system);
    }

    public function testMemoriesSwitchedOffCarryNoNote(): void
    {
        $this->handler(withMemory: true, memoriesEnabled: false)->handleStream($this->prompt('WEB'), [], self::classification(), static function (): void {
        });

        $this->assertNoNote();
        self::assertSame([], array_values(array_filter($this->queued)));
    }

    public function testTheWidgetCarriesNoNote(): void
    {
        $this->handler(withMemory: true)->handleStream($this->prompt('widget'), [], self::classification(), static function (): void {
        }, null, ['channel' => 'WIDGET']);

        $this->assertNoNote();
        self::assertSame([], array_values(array_filter($this->queued)));
    }

    public function testAnIncognitoTurnCarriesNoNote(): void
    {
        $this->handler(withMemory: true)->handleStream($this->prompt('WEB'), [], self::classification(), static function (): void {
        }, null, ['incognito' => true]);

        $this->assertNoNote();
        self::assertSame([], array_values(array_filter($this->queued)));
    }

    public function testAProjectChatKeepsItsOwnNoteInstead(): void
    {
        $this->handler(withMemory: true, wall: ProjectWallStub::closed())->handleStream($this->prompt('WEB'), [], self::classification(), static function (): void {
        });

        $system = $this->lastSystemPrompt();
        self::assertStringContainsString(ChatPromptBlocks::projectMemoryNote(), $system);
        $this->assertNoNote();
    }

    public function testTheNoteKeepsTheSystemPromptTheSameFromTurnToTurn(): void
    {
        $handler = $this->handler(withMemory: true);
        $handler->handleStream($this->prompt('WEB'), [], self::classification(), static function (): void {
        });
        $handler->handleStream($this->prompt('WEB', 'And what about the garden?'), [], self::classification(), static function (): void {
        });

        self::assertCount(2, $this->modelRequests);
        self::assertSame(self::systemPrompt($this->modelRequests[0]), self::systemPrompt($this->modelRequests[1]));
    }

    private function assertNoNote(): void
    {
        $system = $this->lastSystemPrompt();
        self::assertStringNotContainsString(ChatPromptBlocks::memoryChangeNote(true), $system);
        self::assertStringNotContainsString(ChatPromptBlocks::memoryChangeNote(false), $system);
    }

    /**
     * @return array<string, mixed>
     */
    private static function classification(): array
    {
        return ['topic' => 'CHAT', 'language' => 'en'];
    }

    private function lastSystemPrompt(): string
    {
        self::assertNotSame([], $this->modelRequests, 'the model was never asked');

        return self::systemPrompt($this->modelRequests[array_key_last($this->modelRequests)]);
    }

    /**
     * @param array<int, mixed> $request
     */
    private static function systemPrompt(array $request): string
    {
        $system = '';
        foreach ($request as $entry) {
            if (is_array($entry) && 'system' === ($entry['role'] ?? null) && is_string($entry['content'] ?? null)) {
                $system .= $entry['content'];
            }
        }

        return $system;
    }

    private function prompt(string $channel, string $text = 'Small update: I moved to Hamburg last week.'): Message
    {
        $prompt = $this->createStub(Message::class);
        $prompt->method('getUserId')->willReturn(self::USER_ID);
        $prompt->method('getId')->willReturn(900001 + count($this->modelRequests));
        $prompt->method('getChatId')->willReturn(55);
        $prompt->method('getProviderIndex')->willReturn($channel);
        $prompt->method('getText')->willReturn($text);
        $prompt->method('getFileText')->willReturn('');
        $prompt->method('getFilePath')->willReturn('');
        $prompt->method('getFileType')->willReturn('');
        $prompt->method('getTopic')->willReturn('CHAT');
        $prompt->method('getLanguage')->willReturn('en');
        $prompt->method('getUnixTimestamp')->willReturn(1_765_000_000);
        $prompt->method('getDateTime')->willReturn('20251206100000');

        return $prompt;
    }

    private function handler(bool $withMemory, bool $memoriesEnabled = true, ?ProjectMemoryWall $wall = null): ChatHandler
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);
        $user->method('isMemoriesEnabled')->willReturn($memoriesEnabled);
        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($user);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($userRepository);

        $stored = $withMemory ? [[
            'id' => 42,
            'category' => 'personal',
            'key' => 'location',
            'value' => 'Leipzig',
            'score' => 0.95,
        ]] : [];
        $memories = $this->createStub(UserMemoryService::class);
        $memories->method('isAvailable')->willReturn(true);
        $memories->method('embedUserQuery')->willReturn(['embedding' => [0.1, 0.2, 0.3]]);
        $memories->method('embedQueryForMemorySearch')->willReturn(['embedding' => [0.1, 0.2, 0.3]]);
        $memories->method('getMemoryEmbeddingModelId')->willReturn(10);
        $memories->method('searchMemoriesByVector')->willReturnCallback(
            static fn (int $userId, mixed $query, mixed ...$rest): array => null === ($rest['category'] ?? $rest[0] ?? null) ? $stored : [],
        );
        $memories->method('searchRelevantMemories')->willReturn([]);

        $configRepository = $this->createStub(ConfigRepository::class);
        $configRepository->method('getValue')->willReturn(null);
        $digestConfig = new MessageDigestConfig($configRepository);
        $digestSearch = new DigestSearchService(
            $this->createStub(QdrantClientInterface::class),
            $this->createStub(MessageRepository::class),
            $this->createStub(MessageDigestRepository::class),
            $digestConfig,
            new NullLogger(),
            $this->createStub(OtherChatTailRepository::class),
        );

        $aiFacade = $this->createStub(AiFacade::class);
        $aiFacade->method('chat')->willReturnCallback(function (array $messages): array {
            $this->modelRequests[] = $messages;

            return ['content' => 'ok', 'provider' => 'test', 'model' => 'test'];
        });
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $callback): array {
            $this->modelRequests[] = $messages;
            $callback('ok');

            return ['provider' => 'test', 'model' => 'test'];
        });

        $dispatcher = $this->createStub(MemoryExtractionDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (?ExtractMemoriesCommand $command): void {
            $this->queued[] = $command;
        });
        $perfFlag = $this->createStub(PerfPipelineFlag::class);
        $perfFlag->method('isEnabled')->willReturn(true);

        $modelConfig = $this->createStub(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(null);
        $modelConfig->method('resolveUsableModelId')->willReturnCallback(static fn (?int $modelId): ?int => $modelId);

        return ChatHandlerFactory::create(
            $aiFacade,
            $this->createStub(PromptRepository::class),
            $this->createStub(PromptService::class),
            $modelConfig,
            $this->createStub(ModelRepository::class),
            new NullLogger(),
            $this->createStub(VectorSearchService::class),
            $em,
            '/tmp/uploads',
            new UserUploadPathBuilder(),
            $memories,
            new FeedbackConfigService($this->createStub(ConfigRepository::class)),
            $this->createStub(RateLimitService::class),
            $dispatcher,
            $perfFlag,
            $this->createStub(DocumentGeneratorService::class),
            $this->createStub(DocumentImageReferenceResolver::class),
            $this->createStub(DocumentImageCatalog::class),
            new TimeContextBuilder(),
            new KnowledgeContextFormatter(),
            $this->createStub(VisionModelResolver::class),
            $digestSearch,
            $digestConfig,
            $this->createStub(ConversationFileCatalog::class),
            $this->createStub(GeneratedImageVisionFlag::class),
            $this->createStub(StructuredOutputConfig::class),
            new ToolCallingTranslator(new ToolCallingCapability()),
            new ToolCallParser(),
            new RoutingToolset(new SystemCapabilityRegistry()),
            wall: $wall ?? ProjectWallStub::open(),
        );
    }
}
