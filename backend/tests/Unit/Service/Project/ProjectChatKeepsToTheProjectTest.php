<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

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
use App\Service\Project\ProjectOverviewBlock;
use App\Service\Prompt\ChatPromptBlocks;
use App\Service\Prompt\PromptService;
use App\Service\Prompt\TimeContextBuilder;
use App\Service\Prompt\TurnContextBlock;
use App\Service\RAG\VectorSearchService;
use App\Service\RateLimitService;
use App\Service\VectorSearch\QdrantClientInterface;
use App\Service\Vision\VisionModelResolver;
use App\Tests\Support\ChatHandlerFactory;
use App\Tests\Support\ProjectWallStub;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Gate G24: a chat in a project keeps to the project.
 *
 * The person's own stores all hold the marker: a memory, a feedback example,
 * a digest of another chat and the tail of another chat. Twenty turns of a
 * project chat (plain and with a file, answered at once and streamed) never
 * carry it to the model and never queue a memory extraction. The same turn
 * in a plain chat does both, so the test fails when the stores go quiet for
 * another reason.
 */
final class ProjectChatKeepsToTheProjectTest extends TestCase
{
    private const MARKER = 'ZITRONENFALTER';
    private const USER_ID = 7;
    private const CHAT_ID = 55;
    private const OTHER_CHAT_ID = 11;
    private const OTHER_MESSAGE_ID = 424242;

    /** @var list<array<int, array<string, mixed>>> */
    private array $modelRequests = [];

    /** @var list<?ExtractMemoriesCommand> */
    private array $queued = [];

    private UserMemoryService&MockObject $memories;
    private QdrantClientInterface&MockObject $qdrant;
    private OtherChatTailRepository&MockObject $tail;

    public function testGateG24TwentyProjectTurnsNeverCarryThePersonsOwnStoresToTheModel(): void
    {
        $handler = $this->handler(ProjectWallStub::closed());
        $this->memories->expects(self::never())->method('searchMemoriesByVector');
        $this->memories->expects(self::never())->method('searchRelevantMemories');
        $this->qdrant->expects(self::never())->method('searchDigests');
        $this->tail->expects(self::never())->method('findRecentOtherChatTail');

        for ($turn = 1; $turn <= 20; ++$turn) {
            $prompt = $this->prompt($turn, 0 === $turn % 2 ? 'Offer text of the carpenter, 4,200 EUR.' : '');
            if (0 === $turn % 4 || 3 === $turn % 4) {
                $handler->handleStream($prompt, [], ['topic' => 'CHAT', 'language' => 'en'], static function (): void {
                });
            } else {
                $handler->handle($prompt, [], ['topic' => 'CHAT', 'language' => 'en']);
            }
        }

        self::assertCount(20, $this->modelRequests);
        foreach ($this->modelRequests as $i => $request) {
            self::assertStringNotContainsString(self::MARKER, json_encode($request, JSON_THROW_ON_ERROR), 'model request '.($i + 1).' carries the marker');
            self::assertStringContainsString(ChatPromptBlocks::projectMemoryNote(), $this->systemPrompt($request), 'model request '.($i + 1).' does not tell the model that nothing is remembered');
        }
        self::assertSame([], array_values(array_filter($this->queued)), 'a project turn queued a memory extraction');
    }

    public function testGateG24ControlThePlainChatStillReadsAndWritesMemory(): void
    {
        $handler = $this->handler(ProjectWallStub::open());
        $this->memories->expects(self::atLeastOnce())->method('searchMemoriesByVector');
        $this->qdrant->expects(self::once())->method('searchDigests');
        $this->tail->expects(self::once())->method('findRecentOtherChatTail');

        $handler->handle($this->prompt(1, ''), [], ['topic' => 'CHAT', 'language' => 'en']);

        self::assertCount(1, $this->modelRequests);
        $request = json_encode($this->modelRequests[0], JSON_THROW_ON_ERROR);
        self::assertStringContainsString(self::MARKER.' memory', $request);
        self::assertStringContainsString(self::MARKER.' feedback', $request);
        self::assertStringContainsString(self::MARKER.' digest', $request);
        self::assertStringContainsString(self::MARKER.' tail', $request);
        self::assertCount(1, array_filter($this->queued), 'a plain turn queues its memory extraction');
        self::assertStringNotContainsString(ChatPromptBlocks::projectMemoryNote(), $this->systemPrompt($this->modelRequests[0]));
    }

    /**
     * §0 #173: a project chat is told what its project is on every turn,
     * with or without instructions; a plain chat is told nothing of it.
     */
    public function testAProjectTurnWithoutInstructionsCarriesTheOverview(): void
    {
        $overview = ProjectOverviewBlock::render('Kitchen', 'New kitchen for the flat.', 3, ['Offers'], ['hob-offer.pdf'], ['Which hob?']);
        $options = ['project_name' => 'Kitchen', 'project_instructions' => null, 'project_overview' => $overview];
        $handler = $this->handler(ProjectWallStub::closed());
        $this->expectNoReadOfThePersonsOwnStores();

        $handler->handle($this->prompt(1, ''), [], ['topic' => 'CHAT', 'language' => 'en'], null, $options);
        $handler->handleStream($this->prompt(2, ''), [], ['topic' => 'CHAT', 'language' => 'en'], static function (): void {
        }, null, $options);

        self::assertCount(2, $this->modelRequests);
        foreach ($this->modelRequests as $request) {
            $system = $this->systemPrompt($request);
            self::assertStringNotContainsString(ProjectOverviewBlock::OPEN."\n", $system, 'what the project holds changes between turns and stays out of the cached prefix');
            self::assertSame(1, substr_count($system, ChatPromptBlocks::projectContextNote()));
            self::assertStringNotContainsString('Instructions from the owner', $system);
            self::assertSame(1, substr_count($this->turnContext($request), trim($overview)), 'the model is told what the project is, with the message it answers');
        }
    }

    /**
     * G20: the answer call of a project turn reads the conversation from
     * the provider's cache only while the system prompt stays the same.
     * The overview changes after nearly every turn (a chat title, the notes,
     * an item on the board), so it must not be part of that prompt.
     */
    public function testTheSystemPromptOfAProjectChatIsTheSameWhenTheProjectChanged(): void
    {
        $handler = $this->handler(ProjectWallStub::closed());
        $this->expectNoReadOfThePersonsOwnStores();
        $before = ProjectOverviewBlock::render('Kitchen', null, 3, [], ['offer.pdf'], ['Which hob?']);
        $after = ProjectOverviewBlock::render('Kitchen', null, 4, [], ['plan.jpg'], ['Which hob?', 'The worktop']);

        foreach ([$before, $after] as $i => $overview) {
            $handler->handleStream($this->prompt($i + 1, ''), [], ['topic' => 'CHAT', 'language' => 'en'], static function (): void {
            }, null, ['project_name' => 'Kitchen', 'project_instructions' => 'Answer in metric units.', 'project_overview' => $overview]);
        }

        self::assertSame($this->systemPrompt($this->modelRequests[0]), $this->systemPrompt($this->modelRequests[1]));
        self::assertStringContainsString('Files: 3', $this->turnContext($this->modelRequests[0]));
        self::assertStringContainsString('Files: 4', $this->turnContext($this->modelRequests[1]));
    }

    public function testTheProjectBlocksStandBeforeEverythingLookedUp(): void
    {
        $overview = ProjectOverviewBlock::render('Kitchen', null, 3, [], [], []);
        $handler = $this->handler(ProjectWallStub::closed());
        $this->expectNoReadOfThePersonsOwnStores();

        $handler->handle($this->prompt(1, ''), [], ['topic' => 'CHAT', 'language' => 'en'], null, ['project_name' => 'Kitchen', 'project_instructions' => null, 'project_overview' => $overview]);

        $context = $this->turnContext($this->modelRequests[0]);
        $sections = explode("\n\n", $context);
        self::assertStringStartsWith(TurnContextBlock::OPEN, $context);
        self::assertStringContainsString(ProjectOverviewBlock::OPEN, implode("\n\n", \array_slice($sections, 0, 4)), 'a source further down cannot pass for the project block');
    }

    public function testAProjectTurnWithInstructionsCarriesBothBlocks(): void
    {
        $overview = ProjectOverviewBlock::render('Kitchen', null, 0, [], [], []);
        $instructions = ChatPromptBlocks::projectInstructions('Kitchen', 'Answer in metric units.');

        $handler = $this->handler(ProjectWallStub::closed());
        $this->expectNoReadOfThePersonsOwnStores();

        $handler->handle($this->prompt(1, ''), [], ['topic' => 'CHAT', 'language' => 'en'], null, [
            'project_name' => 'Kitchen',
            'project_instructions' => 'Answer in metric units.',
            'project_overview' => $overview,
        ]);

        $system = $this->systemPrompt($this->modelRequests[0]);
        self::assertStringContainsString($instructions.ChatPromptBlocks::projectContextNote(), $system, 'the instructions and the note stay in the system prompt: they change seldom');
        self::assertStringContainsString(trim($overview), $this->turnContext($this->modelRequests[0]));
    }

    public function testAPlainChatCarriesNoProjectBlock(): void
    {
        $handler = $this->handler(ProjectWallStub::open());
        $this->memories->expects(self::atLeastOnce())->method('searchMemoriesByVector');
        $this->qdrant->expects(self::once())->method('searchDigests');
        $this->tail->expects(self::once())->method('findRecentOtherChatTail');

        $handler->handle($this->prompt(1, ''), [], ['topic' => 'CHAT', 'language' => 'en']);

        $system = $this->systemPrompt($this->modelRequests[0]);
        self::assertStringNotContainsString(ProjectOverviewBlock::OPEN, $system);
        self::assertStringNotContainsString('belongs to a project', $system);
    }

    private function expectNoReadOfThePersonsOwnStores(): void
    {
        $this->memories->expects(self::never())->method('searchMemoriesByVector');
        $this->memories->expects(self::never())->method('searchRelevantMemories');
        $this->qdrant->expects(self::never())->method('searchDigests');
        $this->tail->expects(self::never())->method('findRecentOtherChatTail');
    }

    /**
     * @param array<int, mixed> $request
     */
    private function turnContext(array $request): string
    {
        $last = $request[array_key_last($request)] ?? null;
        $content = is_array($last) && 'user' === ($last['role'] ?? null) ? ($last['content'] ?? '') : '';
        if (is_array($content)) {
            $content = implode('', array_map(static fn (mixed $part): string => is_array($part) && is_string($part['text'] ?? null) ? $part['text'] : '', $content));
        }
        $close = is_string($content) ? strpos($content, TurnContextBlock::CLOSE) : false;

        return false === $close ? '' : substr((string) $content, 0, $close);
    }

    /**
     * @param array<int, mixed> $request
     */
    private function systemPrompt(array $request): string
    {
        $system = '';
        foreach ($request as $entry) {
            if (is_array($entry) && 'system' === ($entry['role'] ?? null) && is_string($entry['content'] ?? null)) {
                $system .= $entry['content'];
            }
        }

        return $system;
    }

    private function prompt(int $turn, string $fileText): Message
    {
        $prompt = $this->createStub(Message::class);
        $prompt->method('getUserId')->willReturn(self::USER_ID);
        $prompt->method('getId')->willReturn(900000 + $turn);
        $prompt->method('getChatId')->willReturn(self::CHAT_ID);
        $prompt->method('getText')->willReturn('What did we decide about the kitchen worktop? (turn '.$turn.')');
        $prompt->method('getFileText')->willReturn($fileText);
        $prompt->method('getFilePath')->willReturn('');
        $prompt->method('getFileType')->willReturn('');
        $prompt->method('getTopic')->willReturn('CHAT');
        $prompt->method('getLanguage')->willReturn('en');
        $prompt->method('getUnixTimestamp')->willReturn(time());
        $prompt->method('getDateTime')->willReturn(date('YmdHis'));

        return $prompt;
    }

    private function handler(ProjectMemoryWall $wall): ChatHandler
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);
        $user->method('isMemoriesEnabled')->willReturn(true);
        $userRepository = $this->createStub(UserRepository::class);
        $userRepository->method('find')->willReturn($user);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($userRepository);

        $this->memories = $this->createMock(UserMemoryService::class);
        $this->memories->method('isAvailable')->willReturn(true);
        $this->memories->method('embedUserQuery')->willReturn(['embedding' => [0.1, 0.2, 0.3]]);
        $this->memories->method('embedQueryForMemorySearch')->willReturn(['embedding' => [0.1, 0.2, 0.3]]);
        $this->memories->method('getMemoryEmbeddingModelId')->willReturn(10);
        $stored = static function (int $userId, mixed $query, mixed ...$rest): array {
            $category = $rest['category'] ?? $rest[0] ?? null;

            return [[
                'id' => null === $category ? 42 : 43,
                'category' => $category ?? 'personal',
                'key' => 'butterfly',
                'value' => self::MARKER.(null === $category ? ' memory' : ' feedback'),
                'score' => 0.95,
            ]];
        };
        $this->memories->method('searchMemoriesByVector')->willReturnCallback($stored);
        $this->memories->method('searchRelevantMemories')->willReturnCallback($stored);

        $other = new Message();
        (new \ReflectionProperty(Message::class, 'id'))->setValue($other, self::OTHER_MESSAGE_ID);
        $other->setUserId(self::USER_ID);
        $other->setChatId(self::OTHER_CHAT_ID);
        $other->setProviderIndex('WEB');
        $other->setUnixTimestamp(time());
        $other->setText(self::MARKER.' tail');

        $this->qdrant = $this->createMock(QdrantClientInterface::class);
        $this->qdrant->method('searchDigests')->willReturn([[
            'score' => 0.9,
            'payload' => [
                'message_id' => self::OTHER_MESSAGE_ID + 1,
                'chat_id' => self::OTHER_CHAT_ID,
                'title' => self::MARKER.' digest',
                'channel' => 'web',
                'source_date' => time() - 86400,
            ],
        ]]);
        $digestRepository = $this->createStub(MessageDigestRepository::class);
        $digestRepository->method('findActiveMatches')->willReturnCallback(
            static fn (int $userId, array $messageIds, array $digestIds): array => [
                'message_ids' => $messageIds,
                'digest_ids' => $digestIds,
            ],
        );
        $this->tail = $this->createMock(OtherChatTailRepository::class);
        $this->tail->method('findRecentOtherChatTail')->willReturn([$other]);

        $configRepository = $this->createStub(ConfigRepository::class);
        $configRepository->method('getValue')->willReturn(null);
        $digestConfig = new MessageDigestConfig($configRepository);
        $digestSearch = new DigestSearchService(
            $this->qdrant,
            $this->createStub(MessageRepository::class),
            $digestRepository,
            $digestConfig,
            new NullLogger(),
            $this->tail,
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
            $this->memories,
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
            wall: $wall,
        );
    }
}
