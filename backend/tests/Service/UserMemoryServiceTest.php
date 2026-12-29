<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\AI\Service\AiFacade;
use App\Entity\User;
use App\Entity\UserMemory;
use App\Repository\UserMemoryRepository;
use App\Service\Digest\MessageDigestMaintenance;
use App\Service\Embedding\EmbeddingMetadataService;
use App\Service\Memory\MemoryEmbeddingModelResolver;
use App\Service\Memory\MemorySourceRetirement;
use App\Service\Memory\UserMemoryService;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\VectorSearch\QdrantClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the SQL-backed memory service and its derived Qdrant index.
 */
final class UserMemoryServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject $em;
    private UserMemoryRepository&MockObject $memoryRepository;
    private QdrantClientInterface&MockObject $qdrantClient;
    private AiFacade&MockObject $aiFacade;
    private ModelConfigService&MockObject $modelConfigService;
    private RateLimitService&MockObject $rateLimitService;
    private EmbeddingMetadataService&MockObject $embeddingMetadata;
    private MemoryEmbeddingModelResolver&MockObject $memoryEmbeddingResolver;
    private LoggerInterface&MockObject $logger;
    private UserMemoryService $service;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->memoryRepository = $this->createMock(UserMemoryRepository::class);
        $this->qdrantClient = $this->createMock(QdrantClientInterface::class);
        $this->aiFacade = $this->createMock(AiFacade::class);
        $this->modelConfigService = $this->createMock(ModelConfigService::class);
        $this->rateLimitService = $this->createMock(RateLimitService::class);
        $this->embeddingMetadata = $this->createMock(EmbeddingMetadataService::class);
        $this->memoryEmbeddingResolver = $this->createMock(MemoryEmbeddingModelResolver::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        // Default: stale-filter pass-through so legacy tests behave as before.
        $this->embeddingMetadata->method('filterStaleHits')->willReturnCallback(
            static fn (array $hits) => ['fresh' => $hits, 'stale_count' => 0]
        );

        // Default: resolver returns null model — the legacy tests don't
        // care which model is used because they mock $aiFacade->embed()
        // unconditionally. Specific tests below override this to assert
        // the sticky-model behaviour.
        $this->memoryEmbeddingResolver->method('resolve')->willReturn([
            'provider' => null,
            'model' => null,
            'model_id' => null,
            'vector_dim' => null,
        ]);
        $this->memoryEmbeddingResolver->method('getModelId')->willReturn(null);

        $this->service = $this->serviceWith($this->createStub(MessageDigestMaintenance::class));
    }

    private function serviceWith(MessageDigestMaintenance $digests): UserMemoryService
    {
        return new UserMemoryService(
            $this->em,
            $this->memoryRepository,
            $this->qdrantClient,
            $this->aiFacade,
            $this->modelConfigService,
            $this->rateLimitService,
            $this->embeddingMetadata,
            $this->memoryEmbeddingResolver,
            $this->logger,
            new MemorySourceRetirement($digests),
        );
    }

    public function testIsAvailableDelegatesToQdrantClient(): void
    {
        $this->qdrantClient
            ->expects($this->once())
            ->method('isAvailable')
            ->willReturn(true);

        $result = $this->service->isAvailable();

        $this->assertTrue($result);
    }

    public function testIsAvailableReturnsFalseWhenQdrantUnavailable(): void
    {
        $this->qdrantClient
            ->expects($this->once())
            ->method('isAvailable')
            ->willReturn(false);

        $result = $this->service->isAvailable();

        $this->assertFalse($result);
    }

    public function testIsReachableNowTrustsACachedPositive(): void
    {
        $this->qdrantClient->method('isAvailable')->willReturn(true);
        $this->qdrantClient->expects($this->never())->method('refreshHealth');

        $this->assertTrue($this->service->isReachableNow());
    }

    public function testIsReachableNowReprobesACachedNegative(): void
    {
        $this->qdrantClient->method('isAvailable')->willReturn(false);
        $this->qdrantClient->expects($this->once())->method('refreshHealth')->willReturn(true);

        $this->assertTrue($this->service->isReachableNow());
    }

    public function testGetQdrantClientReturnsClient(): void
    {
        $client = $this->service->getQdrantClient();

        $this->assertSame($this->qdrantClient, $client);
    }

    public function testDeleteMemoryCallsQdrantClient(): void
    {
        $memoryId = 1768900000;
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(123);
        $memory = $this->makeMemory($memoryId, 123);
        $this->memoryRepository->method('findForUser')->willReturn($memory);
        $this->memoryRepository->expects($this->once())->method('remove')->with($memory);

        $this->qdrantClient
            ->expects($this->once())
            ->method('isAvailable')
            ->willReturn(true);

        $this->qdrantClient
            ->expects($this->once())
            ->method('deleteMemory')
            ->with("mem_123_{$memoryId}");

        $this->service->deleteMemory($memoryId, $user);
    }

    public function testDeleteMemorySucceedsFromSqlWhenQdrantUnavailable(): void
    {
        $memoryId = 1768900000;
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(123);
        $memory = $this->makeMemory($memoryId, 123);
        $this->memoryRepository->method('findForUser')->willReturn($memory);
        $this->memoryRepository->expects($this->once())->method('remove')->with($memory);

        $this->qdrantClient
            ->expects($this->once())
            ->method('isAvailable')
            ->willReturn(false);

        $this->qdrantClient
            ->expects($this->never())
            ->method('deleteMemory');

        $this->service->deleteMemory($memoryId, $user);
    }

    public function testCreateMemoryPersistsSqlWhenQdrantUnavailable(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(123);
        $this->memoryRepository->method('countActiveForUser')->willReturn(0);
        $this->memoryRepository->expects($this->once())->method('save');

        $this->qdrantClient
            ->expects($this->once())
            ->method('isAvailable')
            ->willReturn(false);

        $this->qdrantClient
            ->expects($this->never())
            ->method('upsertMemory');

        $memory = $this->service->createMemory($user, 'personal', 'favourite_colour', 'green');

        self::assertSame('green', $memory->value);
    }

    public function testUpdateMemoryPersistsSqlWhenQdrantUnavailable(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(123);
        $memory = $this->makeMemory(1768900000, 123);
        $this->memoryRepository->method('findForUser')->willReturn($memory);
        $this->memoryRepository->expects($this->once())->method('save')->with($memory);

        $this->qdrantClient
            ->expects($this->once())
            ->method('isAvailable')
            ->willReturn(false);

        $this->qdrantClient
            ->expects($this->never())
            ->method('upsertMemory');

        $updated = $this->service->updateMemory(1768900000, $user, 'new value');

        self::assertSame('new value', $updated->value);
    }

    /**
     * Covers the race window where isAvailable() returns true (health cache
     * hit) but the subsequent Qdrant call fails. The service must translate
     * the underlying \RuntimeException into MemoryServiceUnavailableException
     * so the controller returns 503 instead of leaking the raw error as a
     * misleading 400 or 500.
     */
    public function testDeleteMemoryKeepsSqlDeletionWhenQdrantCleanupFails(): void
    {
        $memoryId = 1768900000;
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(123);
        $memory = $this->makeMemory($memoryId, 123);
        $this->memoryRepository->method('findForUser')->willReturn($memory);
        $this->memoryRepository->expects($this->once())->method('remove')->with($memory);

        $this->qdrantClient
            ->expects($this->once())
            ->method('isAvailable')
            ->willReturn(true);

        $this->qdrantClient
            ->expects($this->once())
            ->method('deleteMemory')
            ->with("mem_123_{$memoryId}")
            ->willThrowException(new \RuntimeException('Qdrant request failed: HTTP 500'));

        $this->service->deleteMemory($memoryId, $user);
    }

    /**
     * Same race as above, but for updateMemory() where the failure happens
     * during the preflight getMemory() lookup.
     */
    public function testUpdateMemoryKeepsSqlUpdateWhenQdrantIndexingFails(): void
    {
        $memoryId = 1768900000;
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(123);
        $memory = $this->makeMemory($memoryId, 123);
        $this->memoryRepository->method('findForUser')->willReturn($memory);
        $this->memoryRepository->expects($this->once())->method('save')->with($memory);

        $this->qdrantClient
            ->expects($this->once())
            ->method('isAvailable')
            ->willReturn(true);

        $this->aiFacade->method('embed')
            ->willThrowException(new \RuntimeException('Embedding provider unavailable'));

        $updated = $this->service->updateMemory($memoryId, $user, 'new value');

        self::assertSame('new value', $updated->value);
    }

    public function testServiceIsAvailableWhenQdrantConfigured(): void
    {
        $this->qdrantClient
            ->method('isAvailable')
            ->willReturn(true);

        $result = $this->service->isAvailable();

        $this->assertTrue($result);
    }

    public function testResolveMemoryTagsWithNoTags(): void
    {
        $user = $this->createMock(User::class);

        $result = $this->service->resolveMemoryTags('Hello world', $user);

        $this->assertSame('Hello world', $result);
    }

    public function testResolveMemoryTagsSingleTag(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        $this->memoryRepository->method('findForUser')
            ->with(12345, 1)
            ->willReturn($this->makeMemory(12345, 1, 'Cristian'));

        $result = $this->service->resolveMemoryTags('Hallo [Memory:12345]', $user);

        $this->assertSame('Hallo Cristian', $result);
    }

    public function testResolveMemoryTagsMultipleDifferentTags(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        $this->memoryRepository->method('findForUser')
            ->willReturnCallback(fn (int $memoryId): ?UserMemory => match ($memoryId) {
                111 => $this->makeMemory(111, 1, 'Cristian'),
                222 => $this->makeMemory(222, 1, 'Berlin', 'city'),
                default => null,
            });

        $result = $this->service->resolveMemoryTags(
            'Hallo [Memory:111], du wohnst in [Memory:222]!',
            $user
        );

        $this->assertSame('Hallo Cristian, du wohnst in Berlin!', $result);
    }

    public function testResolveMemoryTagsRepeatedIdOnlyLookedUpOnce(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        $this->memoryRepository->expects($this->once())
            ->method('findForUser')
            ->with(111, 1)
            ->willReturn($this->makeMemory(111, 1, 'Cristian'));

        $result = $this->service->resolveMemoryTags(
            '[Memory:111] ist [Memory:111]',
            $user
        );

        $this->assertSame('Cristian ist Cristian', $result);
    }

    public function testResolveMemoryTagsUnknownIdRemoved(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        $this->memoryRepository->method('findForUser')->willReturn(null);

        $result = $this->service->resolveMemoryTags('Hallo [Memory:99999]!', $user);

        $this->assertSame('Hallo !', $result);
    }

    public function testResolveMemoryTagsHandlesTrailingDots(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        $this->memoryRepository->method('findForUser')
            ->with(12345, 1)
            ->willReturn($this->makeMemory(12345, 1, 'Cristian'));

        $result = $this->service->resolveMemoryTags('Hallo [Memory:12345...]', $user);

        $this->assertSame('Hallo Cristian', $result);
    }

    /**
     * Regression for #948.
     *
     * After an embedding-model swap to a wider model (1024 → 1536) the
     * live path used to call `upsertMemory()` with a 1536-dim vector
     * against a 1024-dim collection. Qdrant returned HTTP 400 and the
     * memory was silently lost — the controller saw a "success" because
     * the upsert exception was swallowed by the worker. The dim safety
     * net MUST short-circuit BEFORE the upsert call so the failure
     * surfaces as a clean RuntimeException (mapped to 503 / 5xx by the
     * outer layers).
     */
    public function testCreateMemoryKeepsSqlRowOnDimensionMismatch(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(123);

        $this->qdrantClient->method('isAvailable')->willReturn(true);
        $this->qdrantClient->method('scrollMemories')->willReturn([]);

        // Collection was created with 1024-dim but the new model produces 1536-dim vectors.
        $this->qdrantClient->method('getMemoriesCollectionInfo')->willReturn([
            'exists' => true,
            'vector_dim' => 1024,
            'points_count' => 15,
            'distance' => 'Cosine',
        ]);

        $this->modelConfigService->method('getDefaultModel')->willReturn(42);
        $this->em->method('getRepository')->willReturn($this->createMock(\Doctrine\ORM\EntityRepository::class));

        $this->aiFacade
            ->method('embed')
            ->willReturn([
                'embedding' => array_fill(0, 1536, 0.1),
                'usage' => ['total_tokens' => 4],
            ]);

        // The upsert MUST NOT be reached — that's the silent-data-loss path.
        $this->qdrantClient->expects($this->never())->method('upsertMemory');

        $memory = $this->service->createMemory($user, 'personal', 'city', 'Berlin');

        self::assertSame('Berlin', $memory->value);
    }

    /**
     * Issue #985 follow-up: after a VECTORIZE swap that left the
     * memories collection frozen, write paths must keep embedding
     * against the *memory-pinned* (sticky) model — NOT the new
     * VECTORIZE default. Without this distinction every new memory
     * would either be rejected (dim mismatch with the still-old
     * collection) or stored in a vector space that's incompatible
     * with every existing point (useless for similarity search).
     *
     * The mock has VECTORIZE = 99 (1536-dim) but the sticky pointer
     * is 42 (3072-dim, matching the collection). We must see embed()
     * receive the STICKY model name, not VECTORIZE's.
     */
    public function testCreateMemoryEmbedsAgainstStickyMemoryModelNotVectorize(): void
    {
        // Override the per-class default to point at a real sticky model.
        $resolver = $this->createMock(MemoryEmbeddingModelResolver::class);
        $resolver->method('resolve')->willReturn([
            'provider' => 'openai',
            'model' => 'text-embedding-3-large',
            'model_id' => 42,
            'vector_dim' => 3072,
        ]);
        $resolver->method('getModelId')->willReturn(42);
        $service = new UserMemoryService(
            $this->em,
            $this->memoryRepository,
            $this->qdrantClient,
            $this->aiFacade,
            $this->modelConfigService,
            $this->rateLimitService,
            $this->embeddingMetadata,
            $resolver,
            $this->logger,
            new MemorySourceRetirement($this->createStub(MessageDigestMaintenance::class)),
        );

        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        $this->qdrantClient->method('isAvailable')->willReturn(true);
        $this->qdrantClient->method('scrollMemories')->willReturn([]);
        $this->qdrantClient->method('getMemoriesCollectionInfo')->willReturn([
            'exists' => true,
            'vector_dim' => 3072,
            'points_count' => 10,
            'distance' => 'Cosine',
        ]);

        // VECTORIZE points at a NARROWER model in BCONFIG (e.g. the
        // operator just swapped to text-embedding-3-small) — the
        // service must ignore it for memory writes.
        $this->modelConfigService->expects(self::any())->method('getDefaultModel')->with('VECTORIZE')->willReturn(99);

        // The crucial assertion: embed() is called with the sticky
        // model's name, not the active VECTORIZE one. If the service
        // ever falls back to VECTORIZE again, this expectation fails.
        $this->aiFacade
            ->expects($this->once())
            ->method('embed')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->callback(function (array $opts): bool {
                    return ('text-embedding-3-large' === ($opts['model'] ?? null))
                        && ('openai' === ($opts['provider'] ?? null));
                })
            )
            ->willReturn([
                'embedding' => array_fill(0, 3072, 0.1),
                'usage' => ['total_tokens' => 4],
            ]);

        $upsertedPayload = null;
        $this->qdrantClient
            ->expects($this->once())
            ->method('upsertMemory')
            ->willReturnCallback(function (string $pointId, array $vector, array $payload) use (&$upsertedPayload): void {
                $upsertedPayload = $payload;
            });

        $service->createMemory($user, 'personal', 'city', 'Berlin');

        // The persisted payload must record the sticky model id so a
        // later stale-filter pass keeps treating these as fresh.
        $this->assertSame(42, $upsertedPayload['embedding_model_id']);
        $this->assertSame(3072, $upsertedPayload['vector_dim']);
        $this->assertSame('text-embedding-3-large', $upsertedPayload['embedding_model']);
    }

    /**
     * #1570: Qdrant can hold memory points that no longer have an active SQL
     * row (SQL reset / failed purge). Those orphans were retrieved and used in
     * replies but never shown in the SQL-backed Memories UI. Retrieval must
     * drop any hit that is not an active SQL row so "X memories used" matches
     * the list the user can actually manage.
     */
    public function testSearchRelevantMemoriesDropsHitsWithoutActiveSqlRow(): void
    {
        $this->aiFacade->method('embed')->willReturn([
            'embedding' => array_fill(0, 8, 0.1),
            'usage' => ['total_tokens' => 3],
        ]);
        $this->em->method('getRepository')->willReturn($this->createMock(\Doctrine\ORM\EntityRepository::class));

        $this->qdrantClient->method('searchMemories')->willReturn([
            ['id' => 'mem_1_10', 'score' => 0.9, 'payload' => ['user_id' => 1, 'category' => 'personal', 'key' => 'age', 'value' => '33']],
            ['id' => 'mem_1_20', 'score' => 0.8, 'payload' => ['user_id' => 1, 'category' => 'personal', 'key' => 'hobby', 'value' => 'homelab']],
        ]);

        // Only memory 10 still has an active SQL row; 20 is a Qdrant orphan.
        $this->memoryRepository->expects($this->once())
            ->method('findActiveByIds')
            ->with(1, [10, 20])
            ->willReturn([10 => $this->makeMemory(10, 1, '33', 'age')]);

        $result = $this->service->searchRelevantMemories(1, 'how old am I?');

        self::assertCount(1, $result);
        self::assertSame(10, $result[0]['id']);
    }

    /**
     * #3527: the index is updated after the SQL row, best effort. When that
     * update failed, the hit still carries the value from before the edit,
     * and the prompt would call it the person's current state. The row is
     * what the person sees on the memory page, so the row is what the turn
     * gets; the score of the search stays.
     */
    public function testAHitWhoseIndexEntryIsOutdatedCarriesTheStoredValue(): void
    {
        $this->aiFacade->method('embed')->willReturn([
            'embedding' => array_fill(0, 8, 0.1),
            'usage' => ['total_tokens' => 3],
        ]);
        $this->em->method('getRepository')->willReturn($this->createMock(\Doctrine\ORM\EntityRepository::class));
        $this->qdrantClient->method('searchMemories')->willReturn([
            ['id' => 'mem_1_10', 'score' => 0.9, 'payload' => ['user_id' => 1, 'category' => 'personal', 'key' => 'favorite_color', 'value' => 'teal', 'updated' => 100]],
        ]);
        $stored = $this->makeMemory(10, 1, 'green', 'favorite_color');
        $this->memoryRepository->method('findActiveByIds')->willReturn([10 => $stored]);

        $result = $this->service->searchRelevantMemories(1, 'which colour do I like?');

        self::assertSame('green', $result[0]['value']);
        self::assertSame($stored->toDTO()->updated, $result[0]['updated']);
        self::assertSame(0.9, $result[0]['score']);
    }

    public function testSearchFallsBackToRecentSqlMemoriesWhenReconcileDropsEveryHit(): void
    {
        $this->aiFacade->method('embed')->willReturn([
            'embedding' => array_fill(0, 8, 0.1),
            'usage' => ['total_tokens' => 3],
        ]);
        $this->em->method('getRepository')->willReturn($this->createMock(\Doctrine\ORM\EntityRepository::class));

        $this->qdrantClient->method('searchMemories')->willReturn([
            ['id' => 'mem_1_10', 'score' => 0.9, 'payload' => ['user_id' => 1, 'category' => 'personal', 'key' => 'age', 'value' => '33']],
        ]);
        $this->memoryRepository->method('findActiveByIds')->willReturn([]);
        $this->memoryRepository->method('findActiveForUser')->willReturn([
            $this->makeMemory(99, 1, 'teal', 'favorite_color'),
        ]);

        $result = $this->service->searchRelevantMemories(1, 'what is my favorite color?');

        self::assertCount(1, $result);
        self::assertSame(99, $result[0]['id']);
        self::assertSame('favorite_color', $result[0]['key']);
        self::assertSame('teal', $result[0]['value']);
    }

    public function testEmptyVectorHitSetDoesNotFallBackToUnrelatedSqlMemories(): void
    {
        $this->aiFacade->method('embed')->willReturn([
            'embedding' => array_fill(0, 8, 0.1),
            'usage' => ['total_tokens' => 3],
        ]);
        $this->em->method('getRepository')->willReturn($this->createMock(\Doctrine\ORM\EntityRepository::class));
        $this->qdrantClient->method('searchMemories')->willReturn([]);
        $this->memoryRepository->expects($this->never())->method('findActiveForUser');

        $result = $this->service->searchRelevantMemories(1, 'something I have never stored');

        self::assertSame([], $result);
    }

    public function testOrphanFallbackPreservesCategoryFilter(): void
    {
        $this->aiFacade->method('embed')->willReturn([
            'embedding' => array_fill(0, 8, 0.1),
            'usage' => ['total_tokens' => 3],
        ]);
        $this->em->method('getRepository')->willReturn($this->createMock(\Doctrine\ORM\EntityRepository::class));
        $this->qdrantClient->method('searchMemories')->willReturn([
            ['id' => 'mem_1_10', 'score' => 0.9, 'payload' => ['user_id' => 1, 'category' => 'work', 'key' => 'age', 'value' => '33']],
        ]);
        $this->memoryRepository->method('findActiveByIds')->willReturn([]);
        $this->memoryRepository->expects($this->once())
            ->method('findActiveForUser')
            ->with(1, 'work', null, self::greaterThan(0))
            ->willReturn([
                $this->makeMemory(77, 1, 'standup notes', 'ritual'),
            ]);

        $result = $this->service->searchRelevantMemories(1, 'standup', 'work');

        self::assertCount(1, $result);
        self::assertSame(77, $result[0]['id']);
    }

    /**
     * The reconciliation is scoped to the user-facing memory load. Hidden
     * feedback namespaces are internal and never appear in the Memories list,
     * so a feedback search (includeHidden=true) must not touch SQL.
     */
    public function testHiddenFeedbackSearchSkipsSqlReconciliation(): void
    {
        $this->aiFacade->method('embed')->willReturn([
            'embedding' => array_fill(0, 8, 0.1),
            'usage' => ['total_tokens' => 3],
        ]);
        $this->em->method('getRepository')->willReturn($this->createMock(\Doctrine\ORM\EntityRepository::class));

        $this->qdrantClient->method('searchMemories')->willReturn([
            ['id' => 'mem_1_10', 'score' => 0.9, 'payload' => ['user_id' => 1, 'category' => 'feedback_negative', 'key' => 'x', 'value' => 'y']],
        ]);

        $this->memoryRepository->expects($this->never())->method('findActiveByIds');

        $result = $this->service->searchRelevantMemories(
            1,
            'query',
            'feedback_negative',
            5,
            0.5,
            'feedback_false_positive',
            true,
        );

        self::assertCount(1, $result);
    }

    /**
     * #3527: the message a memory was taken from says the old value, so it
     * leaves the older context once the person changes that value.
     */
    public function testANewValueRetiresTheMessageTheMemoryWasTakenFrom(): void
    {
        $this->memoryRepository->method('findForUser')->willReturn($this->makeMemory(1768900000, 123, messageId: 4711));

        $this->serviceWith($this->retiring(123, 4711))->updateMemory(1768900000, $this->user(123), 'new value');
    }

    public function testANewValueFromANewMessageRetiresTheOldOneOnly(): void
    {
        $this->memoryRepository->method('findForUser')->willReturn($this->makeMemory(1768900000, 123, messageId: 4711));

        $updated = $this->serviceWith($this->retiring(123, 4711))
            ->updateMemory(1768900000, $this->user(123), 'new value', UserMemory::SOURCE_AI_EDITED, 4800);

        self::assertSame(4800, $updated->messageId);
    }

    public function testTheSameValueKeepsItsMessage(): void
    {
        $this->memoryRepository->method('findForUser')->willReturn($this->makeMemory(1768900000, 123, messageId: 4711));

        $this->serviceWith($this->retiringNothing())->updateMemory(1768900000, $this->user(123), 'old value', key: 'first_name');
    }

    /**
     * The same value comes from another message, and the memory names that
     * one from now on. The one it named would be followed no longer: a later
     * change or delete would retire only the new one, and the earlier
     * statement would stay quotable. So the earlier one is retired now.
     */
    public function testTheSameValueFromAnotherMessageRetiresTheOneTheMemoryNamed(): void
    {
        $this->memoryRepository->method('findForUser')->willReturn($this->makeMemory(1768900000, 123, messageId: 4711));

        $updated = $this->serviceWith($this->retiring(123, 4711))
            ->updateMemory(1768900000, $this->user(123), 'old value', UserMemory::SOURCE_AI_EDITED, 4800);

        self::assertSame(4800, $updated->messageId);
    }

    public function testTheSameValueFromTheSameMessageRetiresNothing(): void
    {
        $this->memoryRepository->method('findForUser')->willReturn($this->makeMemory(1768900000, 123, messageId: 4711));

        $this->serviceWith($this->retiringNothing())
            ->updateMemory(1768900000, $this->user(123), 'old value', UserMemory::SOURCE_AI_EDITED, 4711);
    }

    public function testAValueTakenFromTheSameMessageKeepsThatMessage(): void
    {
        $this->memoryRepository->method('findForUser')->willReturn($this->makeMemory(1768900000, 123, messageId: 4711));

        $this->serviceWith($this->retiringNothing())
            ->updateMemory(1768900000, $this->user(123), 'new value', UserMemory::SOURCE_AI_EDITED, 4711);
    }

    public function testADeletedMemoryRetiresItsMessage(): void
    {
        $this->memoryRepository->method('findForUser')->willReturn($this->makeMemory(1768900000, 123, messageId: 4711));

        $this->serviceWith($this->retiring(123, 4711))->deleteMemory(1768900000, $this->user(123));
    }

    public function testAMemoryWithoutAMessageRetiresNothing(): void
    {
        $this->memoryRepository->method('findForUser')->willReturn($this->makeMemory(1768900000, 123));
        $service = $this->serviceWith($this->retiringNothing());

        $service->updateMemory(1768900000, $this->user(123), 'new value');
        $service->deleteMemory(1768900000, $this->user(123));
    }

    public function testAFeedbackEntryKeepsTheAnswerItRated(): void
    {
        $this->memoryRepository->method('findForUser')
            ->willReturn($this->makeMemory(1768900000, 123, messageId: 4711, category: 'feedback_negative'));
        $service = $this->serviceWith($this->retiringNothing());

        $service->updateMemory(1768900000, $this->user(123), 'new value');
        $service->deleteMemory(1768900000, $this->user(123));
    }

    /**
     * The message is retired before the memory changes. A retirement that
     * cannot be written fails the change, and the person repeats it:
     * otherwise the memory would be new or gone while its old statement
     * stays quotable, and nothing would ever retire it.
     */
    public function testAFailedRetirementFailsTheChangeBeforeItIsStored(): void
    {
        $memory = $this->makeMemory(1768900000, 123, messageId: 4711);
        $this->memoryRepository->method('findForUser')->willReturn($memory);
        $this->memoryRepository->expects($this->never())->method('save');
        $this->memoryRepository->expects($this->never())->method('remove');
        $digests = $this->createStub(MessageDigestMaintenance::class);
        $digests->method('retireSupersededMessage')->willThrowException(new \RuntimeException('database gone'));
        $service = $this->serviceWith($digests);

        try {
            $service->updateMemory(1768900000, $this->user(123), 'new value');
            self::fail('The update went through although its source could not be retired.');
        } catch (\RuntimeException $e) {
            self::assertSame('database gone', $e->getMessage());
        }
        self::assertSame('old value', $memory->getValue());

        $this->expectException(\RuntimeException::class);
        $service->deleteMemory(1768900000, $this->user(123));
    }

    private function retiring(int $userId, int $messageId): MessageDigestMaintenance
    {
        $digests = $this->createMock(MessageDigestMaintenance::class);
        $digests->expects($this->once())->method('retireSupersededMessage')->with($userId, $messageId);

        return $digests;
    }

    private function retiringNothing(): MessageDigestMaintenance
    {
        $digests = $this->createMock(MessageDigestMaintenance::class);
        $digests->expects($this->never())->method('retireSupersededMessage');

        return $digests;
    }

    private function user(int $id): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    private function makeMemory(
        int $id,
        int $userId,
        string $value = 'old value',
        string $key = 'name',
        ?int $messageId = null,
        string $category = 'personal',
    ): UserMemory {
        return new UserMemory(
            id: $id,
            userId: $userId,
            category: $category,
            key: $key,
            value: $value,
            source: UserMemory::SOURCE_USER_CREATED,
            messageId: $messageId,
        );
    }
}
