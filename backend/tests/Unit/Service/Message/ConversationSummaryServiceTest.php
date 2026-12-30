<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message;

use App\AI\Service\AiFacade;
use App\Entity\ChatSummary;
use App\Entity\Message;
use App\Repository\ChatSummaryRepository;
use App\Repository\ConfigRepository;
use App\Repository\MessageRepository;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Message\ConversationSummaryConfigService;
use App\Service\Message\ConversationSummaryService;
use App\Service\ModelConfigService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Unit tests for the async, incremental rolling conversation summary.
 *
 * Hot path ({@see ConversationSummaryService::buildRollingContext()}) must
 * never call the AI. The worker path ({@see ConversationSummaryService::refresh()})
 * owns every summarizer round-trip.
 *
 * Storage is read-through: the Redis-shaped cache in front, durable
 * BCHATSUMMARIES rows behind (represented here by an in-memory fake).
 */
class ConversationSummaryServiceTest extends TestCase
{
    /** Mirror of ConversationSummaryService::configFingerprint() for defaults. */
    private const DEFAULT_FINGERPRINT_PARTS = [4000, 3, 8000, 'v2-async'];

    private AiFacade&MockObject $aiFacade;
    private ModelConfigService&MockObject $modelConfigService;
    private MessageRepository&MockObject $messageRepository;
    private ChatSummaryRepository&MockObject $chatSummaryRepository;
    private ArrayAdapter $cache;

    /** In-memory durable rows keyed by chat id, shared across service instances. */
    /** @var array<int, ChatSummary> */
    private array $durableRows = [];

    /** Chats deleted meanwhile: the real upsert finds no chat and writes nothing. */
    /** @var array<int, true> */
    private array $deletedChats = [];

    protected function setUp(): void
    {
        $this->aiFacade = $this->createMock(AiFacade::class);
        $this->modelConfigService = $this->createMock(ModelConfigService::class);
        $this->messageRepository = $this->createMock(MessageRepository::class);
        $this->chatSummaryRepository = $this->makeDurableFake();
        $this->cache = new ArrayAdapter();
        $this->modelConfigService->method('getSummaryModelConfig')->willReturn([
            'provider' => 'groq',
            'model' => 'gpt-oss-120b',
            'model_id' => 300,
        ]);
    }

    /**
     * A ChatSummaryRepository mock that behaves like the real table: upsert()
     * stores a row per chat id and findOneByChatId() serves it back.
     */
    private function makeDurableFake(): ChatSummaryRepository&MockObject
    {
        $repo = $this->createMock(ChatSummaryRepository::class);
        $repo->method('upsert')->willReturnCallback(
            function (int $chatId, int $userId, string $summary, int $upToMessageId, int $summarizedCount, string $fingerprint): bool {
                if (isset($this->deletedChats[$chatId])) {
                    return false;
                }
                $this->durableRows[$chatId] = (new ChatSummary())
                    ->setChatId($chatId)
                    ->setUserId($userId)
                    ->setSummary($summary)
                    ->setUpToMessageId($upToMessageId)
                    ->setSummarizedCount($summarizedCount)
                    ->setFingerprint($fingerprint)
                    ->setUpdated(time());

                return true;
            },
        );
        $repo->method('findOneByChatId')->willReturnCallback(
            fn (int $chatId): ?ChatSummary => $this->durableRows[$chatId] ?? null,
        );

        return $repo;
    }

    /**
     * @param array<string, string> $configOverrides
     */
    private function makeService(array $configOverrides = [], ?SharedChats $shared = null): ConversationSummaryService
    {
        $repo = $this->createStub(ConfigRepository::class);
        $repo->method('getValue')->willReturnCallback(
            static fn (int $ownerId, string $group, string $setting): ?string => $configOverrides[$setting] ?? null,
        );

        return new ConversationSummaryService(
            $this->aiFacade,
            $this->modelConfigService,
            new ConversationSummaryConfigService($repo),
            $this->messageRepository,
            $this->chatSummaryRepository,
            $this->cache,
            new NullLogger(),
            $shared,
        );
    }

    private function makeMessage(int $id, string $direction, string $text): Message&MockObject
    {
        $msg = $this->createMock(Message::class);
        $msg->method('getId')->willReturn($id);
        $msg->method('getDirection')->willReturn($direction);
        $msg->method('getText')->willReturn($text);
        $msg->method('getFileText')->willReturn('');
        $msg->method('getFileType')->willReturn('');
        $msg->method('getUnixTimestamp')->willReturn(1_700_000_000 + $id);

        return $msg;
    }

    /**
     * @return list<Message>
     */
    private function makeShortWindow(int $firstId, int $count): array
    {
        $window = [];
        for ($i = $firstId; $i < $firstId + $count; ++$i) {
            $window[] = $this->makeMessage($i, 0 === $i % 2 ? 'OUT' : 'IN', "message-{$i} ".str_repeat('x', 50));
        }

        return $window;
    }

    /**
     * @return list<Message>
     */
    private function makeChat(int $count): array
    {
        return $this->makeShortWindow(1, $count);
    }

    public function testDisabledReturnsNotAppliedAndNeverCallsAi(): void
    {
        $this->aiFacade->expects($this->never())->method('chat');

        $result = $this->makeService(['ENABLED' => '0'])->buildRollingContext(
            $this->makeChat(40),
            40,
            7,
            100,
        );

        self::assertFalse($result->applied);
    }

    public function testHotPathNeverCallsAiEvenOnAColdStore(): void
    {
        // Cold start: older span exists but nothing is stored yet. The hot path
        // injects a raw excerpt of the older span — never blocks on the summarizer.
        $chat = $this->makeChat(40);
        $window = array_slice($chat, -15);
        $older = array_slice($chat, 0, 25);

        $this->messageRepository->method('findIdBefore')->willReturn(25);
        $this->messageRepository->method('findMessagesBetween')->willReturn($older);
        $this->aiFacade->expects($this->never())->method('chat');

        $result = $this->makeService()->buildRollingContext($window, count($chat), 7, 100);

        self::assertTrue($result->applied);
        self::assertIsString($result->summary);
        self::assertStringContainsString('not yet condensed', $result->summary);
        self::assertStringContainsString('message-1', $result->summary);
        self::assertSame($window, $result->recentMessages);
    }

    public function testHotPathReadsTheStoredSummaryWithoutCallingAi(): void
    {
        $chat = $this->makeChat(40);
        $window = array_slice($chat, -15);

        $this->messageRepository->method('findIdBefore')->willReturn(25);
        $this->aiFacade->expects($this->never())->method('chat');

        $service = $this->makeService();
        // Seed the store the way the worker would after a previous refresh.
        self::assertTrue($this->seedStoreViaRefresh($service, $chat, 'STORED SUMMARY'));

        $result = $service->buildRollingContext($window, count($chat), 7, 100);

        self::assertTrue($result->applied);
        self::assertSame('STORED SUMMARY', $result->summary);
        self::assertSame($window, $result->recentMessages);
    }

    public function testHotPathAppendsRawGapWhenStoreIsOneTurnBehind(): void
    {
        $chat = $this->makeChat(40);
        $window = array_slice($chat, -15); // ids 26..40, olderLastId = 25

        $this->messageRepository->method('findIdBefore')->willReturn(25);
        // Store covers only up to 23 — messages 24 and 25 are the gap.
        $gap = [$chat[23], $chat[24]]; // ids 24, 25
        $this->messageRepository->expects($this->once())
            ->method('findMessagesBetween')
            ->with(7, 100, 23, 25)
            ->willReturn($gap);
        $this->aiFacade->expects($this->never())->method('chat');

        $service = $this->makeService();
        $this->seedStoreViaRefresh($service, array_slice($chat, 0, 23), 'PREVIOUS', upToOverride: 23);

        $result = $service->buildRollingContext($window, count($chat), 7, 100);

        self::assertTrue($result->applied);
        self::assertIsString($result->summary);
        self::assertStringContainsString('PREVIOUS', $result->summary);
        self::assertStringContainsString('not yet condensed', $result->summary);
        self::assertStringContainsString('message-24', $result->summary);
        self::assertStringContainsString('message-25', $result->summary);
    }

    /** People can say a lot to each other between two answers, and the store is brought up to date after an answer only. */
    public function testWhatSeveralPeopleSaidSinceTheLastAnswerIsReadFromItsEnd(): void
    {
        $chat = $this->makeShortWindow(1, 300);
        $this->messageRepository->method('findIdBefore')->willReturn(285);
        $limits = [];
        $this->messageRepository->method('findMessagesBetween')->willReturnCallback(static function (int $userId, int $chatId, int $after, int $upTo, int $limit = 0) use ($chat, &$limits): array {
            $limits[] = $limit;

            return array_slice($chat, 0, 285);
        });
        $this->aiFacade->expects($this->never())->method('chat');
        $shared = $this->createStub(SharedChats::class);
        $shared->method('countsId')->willReturn(true);
        $shared->method('named')->willReturnArgument(1);

        $alone = (string) $this->makeService()->buildRollingContext(array_slice($chat, -15), 300, 7, 100)->summary;
        $together = (string) $this->makeService(shared: $shared)->buildRollingContext(array_slice($chat, -15), 300, 7, 100)->summary;

        self::assertSame([20, 150], $limits);
        self::assertLessThan(4000, mb_strlen($alone));
        self::assertGreaterThan(8000, mb_strlen($together));
        self::assertStringContainsString('message-285 ', $together, 'the newest words count');
        self::assertStringNotContainsString('message-1 ', $together);
    }

    public function testRefreshBootstrapsFromScratch(): void
    {
        $chat = $this->makeChat(40);
        $this->messageRepository->method('findAllByChatId')->willReturn($chat);

        $captured = null;
        $this->aiFacade->expects($this->once())->method('chat')->willReturnCallback(
            function (array $messages) use (&$captured): array {
                $captured = $messages;

                return ['content' => 'BOOTSTRAP SUMMARY', 'provider' => 'groq', 'model' => 'gpt-oss-120b'];
            },
        );

        $wrote = $this->makeService()->refresh(100, 7);

        self::assertTrue($wrote);
        self::assertNotNull($captured);
        $system = $captured[0]['content'] ?? '';
        self::assertStringContainsString('Already covered', $system);
        self::assertStringContainsString('Open questions', $system);
        self::assertStringContainsString('gradient', strtolower($system));
    }

    public function testContinuationRequestsDoNotPushTheirAnswerIntoTheSummary(): void
    {
        $answer = $this->makeChat(2)[1];
        $answer->setDirection('OUT')->setText(str_repeat('A', 9000));
        $requests = array_map(
            static fn (Message $m): Message => $m->setDirection('IN')->setTopic(Message::CONTINUE_TOPIC),
            array_slice($this->makeChat(4), 2),
        );
        $this->messageRepository->method('findAllByChatId')->willReturn([$answer, ...$requests]);
        $this->aiFacade->expects($this->never())->method('chat');

        self::assertFalse($this->makeService()->refresh(100, 7));
    }

    /** What a summary passed over never comes back into it, so it stops where somebody still waits for an answer. */
    public function testASummaryStopsAtAMessageThatWaitsAndLeavesOutOneThatGetsNoAnswer(): void
    {
        $chat = $this->makeChat(60);
        $statuses = new \ArrayObject([2 => 'unanswered', 40 => 'waiting']);
        foreach ([2, 40] as $id) {
            $message = $this->makeMessage($id, 'IN', "message-{$id} ");
            $message->method('getStatus')->willReturnCallback(static fn (): string => (string) $statuses[$id]);
            $chat[$id - 1] = $message;
        }
        $this->messageRepository->method('findAllByChatId')->willReturn($chat);
        $told = [];
        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages) use (&$told): array {
            $told[] = $messages[1]['content'] ?? '';

            return ['content' => 'SUMMARY', 'provider' => 'groq', 'model' => 'gpt-oss-120b'];
        });

        // The last 15 messages are read as they are, so they are not in the summary yet.
        self::assertTrue($this->makeService()->refresh(100, 7));
        self::assertSame(24, $this->durableRows[100]->getUpToMessageId());
        $statuses[40] = 'complete';
        self::assertTrue($this->makeService()->refresh(100, 7));
        self::assertSame(45, $this->durableRows[100]->getUpToMessageId());

        self::assertCount(2, $told);
        self::assertStringNotContainsString('message-2 ', $told[0]);
        self::assertStringContainsString('message-24 ', $told[0]);
        self::assertStringContainsString('message-40 ', $told[1], 'answered, it is told like any other');
    }

    public function testRefreshIncrementalFoldsOnlyNewMessages(): void
    {
        $chat = $this->makeChat(40);
        $this->messageRepository->method('findAllByChatId')->willReturn($chat);

        $service = $this->makeService();
        // Seed a store that covers up to message 23 — two messages short of
        // the current olderLastId (25 for a 15-msg verbatim window of short
        // turns).
        $this->seedStoreViaRefresh($service, array_slice($chat, 0, 23), 'PREVIOUS SUMMARY', upToOverride: 23);

        $captured = null;
        $this->aiFacade->expects($this->once())->method('chat')->willReturnCallback(
            function (array $messages) use (&$captured): array {
                $captured = $messages;

                return ['content' => 'FOLDED SUMMARY', 'provider' => 'groq', 'model' => 'gpt-oss-120b'];
            },
        );

        self::assertTrue($service->refresh(100, 7));
        self::assertNotNull($captured);
        $system = $captured[0]['content'] ?? '';
        $user = $captured[1]['content'] ?? '';
        self::assertStringContainsString('PREVIOUS rolling summary', $system);
        self::assertStringContainsString('PREVIOUS SUMMARY', $user);
        self::assertStringContainsString('Newly aged-out', $user);
        // Only the gap (24, 25), not the whole older span.
        self::assertStringContainsString('message-24', $user);
        self::assertStringContainsString('message-25', $user);
        self::assertStringNotContainsString('message-1 ', $user);
    }

    public function testRefreshNoOpsWhenStoreAlreadyCoversTheOlderSpan(): void
    {
        $chat = $this->makeChat(40);
        $this->messageRepository->method('findAllByChatId')->willReturn($chat);

        $service = $this->makeService();
        $this->aiFacade->expects($this->once())->method('chat')->willReturn(
            ['content' => 'FRESH', 'provider' => 'groq', 'model' => 'gpt-oss-120b'],
        );
        self::assertTrue($service->refresh(100, 7));

        // Second call: store is current → no AI call.
        $this->aiFacade = $this->createMock(AiFacade::class);
        $this->aiFacade->expects($this->never())->method('chat');
        $service = new ConversationSummaryService(
            $this->aiFacade,
            $this->modelConfigService,
            new ConversationSummaryConfigService($this->createStub(ConfigRepository::class)),
            $this->messageRepository,
            $this->chatSummaryRepository,
            $this->cache,
            new NullLogger(),
        );

        self::assertFalse($service->refresh(100, 7));
    }

    public function testVerbatimTailNeverGrowsBeyondTheCallersWindow(): void
    {
        $chat = $this->makeChat(40);
        $window = array_slice($chat, -15);

        $this->messageRepository->method('findIdBefore')->willReturn(25);
        $this->aiFacade->expects($this->never())->method('chat');

        $service = $this->makeService();
        $this->seedStoreViaRefresh($service, $chat, 'STORED');

        $result = $service->buildRollingContext($window, count($chat), 7, 100);

        self::assertTrue($result->applied);
        self::assertSame($window, $result->recentMessages);
    }

    /**
     * The whole point of the durable layer: a cache eviction (TTL expiry,
     * Redis restart) between turns must NOT lose the summary — exactly the
     * situation of email/WhatsApp users answering hours or days later.
     */
    public function testCacheExpiryNoLongerLosesTheSummary(): void
    {
        $chat = $this->makeChat(40);
        $window = array_slice($chat, -15);

        $this->messageRepository->method('findIdBefore')->willReturn(25);
        $this->aiFacade->expects($this->never())->method('chat');

        $service = $this->makeService();
        self::assertTrue($this->seedStoreViaRefresh($service, $chat, 'DURABLE SUMMARY'));

        // Simulate the TTL expiring / Redis being wiped between turns.
        $this->cache->clear();

        $result = $service->buildRollingContext($window, count($chat), 7, 100);

        self::assertTrue($result->applied);
        self::assertIsString($result->summary);
        self::assertStringContainsString('DURABLE SUMMARY', $result->summary);
    }

    public function testDurableFallbackRewarmsTheCache(): void
    {
        $chat = $this->makeChat(40);
        $window = array_slice($chat, -15);

        $this->messageRepository->method('findIdBefore')->willReturn(25);

        $service = $this->makeService();
        self::assertTrue($this->seedStoreViaRefresh($service, $chat, 'DURABLE SUMMARY'));
        $this->cache->clear();

        self::assertTrue($service->buildRollingContext($window, count($chat), 7, 100)->applied);

        // The DB read must have re-warmed the cache under the production key.
        $key = sprintf('conv_summary.chat.%d.%s', 100, $this->defaultFingerprint());
        self::assertTrue($this->cache->getItem($key)->isHit());
    }

    public function testDurableRowWrittenUnderDifferentConfigIsTreatedAsCold(): void
    {
        $chat = $this->makeChat(40);
        $window = array_slice($chat, -15);

        $this->messageRepository->method('findIdBefore')->willReturn(25);
        $this->messageRepository->method('findMessagesBetween')->willReturn(array_slice($chat, 0, 25));
        $this->aiFacade->expects($this->never())->method('chat');

        // Row exists but was produced under other summary settings.
        $this->durableRows[100] = (new ChatSummary())
            ->setChatId(100)
            ->setUserId(7)
            ->setSummary('STALE-CONFIG SUMMARY')
            ->setUpToMessageId(25)
            ->setSummarizedCount(25)
            ->setFingerprint('0000deadbeef0000')
            ->setUpdated(time());

        $result = $this->makeService()->buildRollingContext($window, count($chat), 7, 100);

        self::assertTrue($result->applied);
        self::assertIsString($result->summary);
        self::assertStringNotContainsString('STALE-CONFIG SUMMARY', $result->summary);
        self::assertStringContainsString('not yet condensed', $result->summary);
    }

    public function testRefreshPersistsTheDurableRow(): void
    {
        $chat = $this->makeChat(40);
        $this->messageRepository->method('findAllByChatId')->willReturn($chat);
        $this->aiFacade->method('chat')->willReturn(
            ['content' => 'FRESH', 'provider' => 'groq', 'model' => 'gpt-oss-120b'],
        );

        self::assertTrue($this->makeService()->refresh(100, 7));

        self::assertArrayHasKey(100, $this->durableRows);
        $row = $this->durableRows[100];
        self::assertSame('FRESH', $row->getSummary());
        self::assertSame(7, $row->getUserId());
        self::assertSame($this->defaultFingerprint(), $row->getFingerprint());
        self::assertGreaterThan(0, $row->getUpToMessageId());
    }

    public function testARefreshPausedWhileItsChatIsDeletedWritesNothingAnywhere(): void
    {
        $this->messageRepository->method('findAllByChatId')->willReturn($this->makeChat(40));
        $this->aiFacade->method('chat')->willReturnCallback(function (): array {
            $this->deletedChats[100] = true;

            return ['content' => 'SUMMARY OF A DELETED CHAT', 'provider' => 'groq', 'model' => 'gpt-oss-120b'];
        });

        self::assertFalse($this->makeService()->refresh(100, 7));

        self::assertArrayNotHasKey(100, $this->durableRows);
        self::assertFalse($this->cache->getItem(sprintf('conv_summary.chat.%d.%s', 100, $this->defaultFingerprint()))->isHit());
    }

    /**
     * Seed the Redis-shaped store. When {@see $upToOverride} is set the entry
     * is written directly (avoids the verbatim-budget no-op on short histories);
     * otherwise a real {@see ConversationSummaryService::refresh()} runs so the
     * store key / fingerprint stay in lock-step with production.
     *
     * @param list<Message> $historyForRefresh
     */
    private function seedStoreViaRefresh(
        ConversationSummaryService $service,
        array $historyForRefresh,
        string $summaryText,
        ?int $upToOverride = null,
    ): bool {
        if (null !== $upToOverride) {
            $this->writeStoreDirectly($summaryText, $upToOverride, $upToOverride);

            return true;
        }

        $repo = $this->createMock(MessageRepository::class);
        $repo->method('findAllByChatId')->willReturn($historyForRefresh);

        $ai = $this->createMock(AiFacade::class);
        $ai->method('chat')->willReturn([
            'content' => $summaryText,
            'provider' => 'groq',
            'model' => 'gpt-oss-120b',
        ]);

        $seeder = new ConversationSummaryService(
            $ai,
            $this->modelConfigService,
            new ConversationSummaryConfigService($this->createStub(ConfigRepository::class)),
            $repo,
            $this->chatSummaryRepository,
            $this->cache,
            new NullLogger(),
        );

        return $seeder->refresh(100, 7);
    }

    private function defaultFingerprint(): string
    {
        // Mirror ConversationSummaryService::configFingerprint() defaults.
        return md5(implode(':', self::DEFAULT_FINGERPRINT_PARTS));
    }

    private function writeStoreDirectly(string $summary, int $upToMessageId, int $summarizedCount): void
    {
        $key = sprintf('conv_summary.chat.%d.%s', 100, $this->defaultFingerprint());
        $item = $this->cache->getItem($key);
        $item->set([
            'summary' => $summary,
            'upToMessageId' => $upToMessageId,
            'summarizedCount' => $summarizedCount,
        ]);
        $item->expiresAfter(3600);
        $this->cache->save($item);
    }
}
