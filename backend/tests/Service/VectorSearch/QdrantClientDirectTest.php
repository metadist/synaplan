<?php

declare(strict_types=1);

namespace App\Tests\Service\VectorSearch;

use App\Service\VectorSearch\QdrantClientDirect;
use App\Service\VectorSearch\QdrantPointId;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Tests for QdrantClientDirect — talks to Qdrant REST API directly.
 *
 * These tests use a callback-style MockHttpClient that routes by URL path,
 * not a fixed response list. That keeps tests robust against future internal
 * optimisations (parallel index creation, extra health probes, caching, …)
 * that change the exact sequence of HTTP calls but not the observable
 * contract for any given endpoint.
 */
final class QdrantClientDirectTest extends TestCase
{
    private const QDRANT_URL = 'http://localhost:6333';

    /**
     * Build a QdrantClientDirect backed by a route-based MockHttpClient.
     *
     * Each responder is called with no arguments; tests that need to
     * inspect what was sent pass an array in by reference as `$calls`
     * and assert against it after the fact. The one-call-per-responder
     * zero-arg contract matches the `fn () => ...` form used below.
     *
     * @param array<string, callable():MockResponse>                                  $routes Map of path-suffix => responder callback
     * @param list<array{method: string, path: string, query: string, body: ?string}> $calls
     */
    private function buildClient(array $routes, array &$calls = [], ?LoggerInterface $logger = null, string $apiKey = ''): QdrantClientDirect
    {
        $factory = function (string $method, string $url, array $options) use ($routes, &$calls): MockResponse {
            $path = (string) (parse_url($url, \PHP_URL_PATH) ?? '');
            $query = (string) (parse_url($url, \PHP_URL_QUERY) ?? '');
            $body = isset($options['body']) && is_string($options['body']) ? $options['body'] : null;
            $calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body];

            foreach ($routes as $suffix => $responder) {
                if (str_ends_with($path, $suffix)) {
                    return $responder();
                }
            }

            return new MockResponse('No route matched '.$method.' '.$path, ['http_code' => 599]);
        };

        return new QdrantClientDirect(
            httpClient: new MockHttpClient($factory),
            qdrantUrl: self::QDRANT_URL,
            logger: $logger ?? new NullLogger(),
            qdrantApiKey: $apiKey,
        );
    }

    private function okEmpty(): MockResponse
    {
        return new MockResponse(
            json_encode(['result' => ['status' => 'completed'], 'status' => 'ok']),
            ['http_code' => 200],
        );
    }

    public function testUpsertMemoryIssuesAtomicBatchDeleteThenUpsert(): void
    {
        $calls = [];
        $client = $this->buildClient([
            // ensureMemoriesCollection: GET collection exists
            '/collections/user_memories' => fn () => new MockResponse(
                json_encode(['result' => ['status' => 'green']]),
                ['http_code' => 200]
            ),
            // idempotent payload-index creation (any number of calls)
            '/collections/user_memories/index' => fn () => $this->okEmpty(),
            // the batch endpoint — the heart of upsertMemory
            '/collections/user_memories/points/batch' => fn () => new MockResponse(
                json_encode(['result' => [['status' => 'completed'], ['status' => 'completed']], 'status' => 'ok']),
                ['http_code' => 200]
            ),
        ], $calls);

        $client->upsertMemory(
            pointId: 'mem_1_123',
            vector: array_fill(0, 1024, 0.5),
            payload: ['user_id' => 1, 'category' => 'test', 'key' => 'k', 'value' => 'v', 'source' => 'user_created', 'active' => true],
        );

        $batchCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_ends_with($c['path'], '/points/batch'),
        ));
        $this->assertCount(1, $batchCalls, 'upsertMemory must make exactly one batch request, not a sequence of delete+put');
        $this->assertStringContainsString('wait=true', $batchCalls[0]['query']);

        $body = json_decode((string) $batchCalls[0]['body'], true);
        $this->assertIsArray($body);
        $this->assertArrayHasKey('operations', $body);
        $this->assertCount(2, $body['operations']);
        $this->assertArrayHasKey('delete', $body['operations'][0]);
        $this->assertArrayHasKey('upsert', $body['operations'][1]);
        $this->assertSame(
            ['must' => [['key' => '_point_id', 'match' => ['value' => 'mem_1_123']]]],
            $body['operations'][0]['delete']['filter'],
            'delete must be scoped by `_point_id` payload filter, not by primary ID',
        );

        $upsertedPoint = $body['operations'][1]['upsert']['points'][0];
        $this->assertSame(QdrantPointId::uuidFor('mem_1_123'), $upsertedPoint['id']);
        $this->assertSame('mem_1_123', $upsertedPoint['payload']['_point_id']);
    }

    public function testGetMemoryUsesPointIdPayloadFilterNotPrimaryKey(): void
    {
        $calls = [];
        $client = $this->buildClient([
            '/collections/user_memories/points/scroll' => fn () => new MockResponse(
                json_encode(['result' => ['points' => [], 'next_page_offset' => null]]),
                ['http_code' => 200],
            ),
        ], $calls);

        $client->getMemory('mem_1_123');

        $scrollCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_ends_with($c['path'], '/points/scroll'),
        ));
        $this->assertCount(1, $scrollCalls);

        $body = json_decode((string) $scrollCalls[0]['body'], true);
        $this->assertArrayNotHasKey('ids', $body, 'getMemory must not lookup by primary ID');
        $this->assertArrayHasKey('filter', $body);
        $this->assertSame('_point_id', $body['filter']['must'][0]['key']);
        $this->assertSame('mem_1_123', $body['filter']['must'][0]['match']['value']);
    }

    public function testGetMemoryReturnsPayloadWhenFound(): void
    {
        $client = $this->buildClient([
            '/collections/user_memories/points/scroll' => fn () => new MockResponse(
                json_encode([
                    'result' => [
                        'points' => [[
                            'id' => 'anything',
                            'payload' => [
                                '_point_id' => 'mem_1_123',
                                'user_id' => 1,
                                'category' => 'test',
                                'key' => 'k',
                                'value' => 'v',
                            ],
                        ]],
                        'next_page_offset' => null,
                    ],
                ]),
                ['http_code' => 200],
            ),
        ]);

        $result = $client->getMemory('mem_1_123');

        $this->assertIsArray($result);
        $this->assertSame(1, $result['user_id']);
        $this->assertSame('test', $result['category']);
    }

    public function testGetMemoryReturnsNullWhenNotFound(): void
    {
        $client = $this->buildClient([
            '/collections/user_memories/points/scroll' => fn () => new MockResponse(
                json_encode(['result' => ['points' => [], 'next_page_offset' => null]]),
                ['http_code' => 200],
            ),
        ]);

        $this->assertNull($client->getMemory('mem_1_missing'));
    }

    public function testDeleteMemoryUsesPointIdPayloadFilterNotPrimaryKey(): void
    {
        $calls = [];
        $client = $this->buildClient([
            '/collections/user_memories/points/delete' => fn () => $this->okEmpty(),
        ], $calls);

        $client->deleteMemory('mem_1_123');

        $deleteCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_ends_with($c['path'], '/points/delete'),
        ));
        $this->assertCount(1, $deleteCalls);
        $this->assertStringContainsString('wait=true', $deleteCalls[0]['query']);

        $body = json_decode((string) $deleteCalls[0]['body'], true);
        $this->assertArrayNotHasKey('points', $body, 'deleteMemory must not send primary-ID list; that breaks legacy int-keyed points');
        $this->assertArrayHasKey('filter', $body);
        $this->assertSame('_point_id', $body['filter']['must'][0]['key']);
        $this->assertSame('mem_1_123', $body['filter']['must'][0]['match']['value']);
    }

    /**
     * Regression test for the scroll-dedup safety net. Until the one-shot
     * legacy migration runs, the same logical memory can exist under BOTH
     * an integer primary and a UUID primary. Scroll must not show both.
     */
    public function testScrollMemoriesDedupesDuplicateLogicalPoints(): void
    {
        $client = $this->buildClient([
            '/collections/user_memories/points/scroll' => fn () => new MockResponse(
                json_encode([
                    'result' => [
                        'points' => [
                            [
                                'id' => 82402287705672322, // legacy int
                                'payload' => [
                                    '_point_id' => 'mem_1_dup',
                                    'user_id' => 1,
                                    'category' => 'a',
                                    'key' => 'k',
                                    'value' => 'legacy-copy',
                                    'active' => true,
                                ],
                            ],
                            [
                                'id' => QdrantPointId::uuidFor('mem_1_dup'), // UUID copy
                                'payload' => [
                                    '_point_id' => 'mem_1_dup',
                                    'user_id' => 1,
                                    'category' => 'a',
                                    'key' => 'k',
                                    'value' => 'uuid-copy',
                                    'active' => true,
                                ],
                            ],
                            [
                                'id' => 'different-uuid',
                                'payload' => [
                                    '_point_id' => 'mem_1_other',
                                    'user_id' => 1,
                                    'category' => 'a',
                                    'key' => 'k2',
                                    'value' => 'other',
                                    'active' => true,
                                ],
                            ],
                        ],
                        'next_page_offset' => null,
                    ],
                ]),
                ['http_code' => 200],
            ),
        ]);

        $memories = $client->scrollMemories(userId: 1);
        $logicalIds = array_map(static fn (array $m): string => $m['id'], $memories);

        $this->assertCount(2, $memories, 'duplicate logical points must collapse into one entry');
        $this->assertSame(['mem_1_dup', 'mem_1_other'], $logicalIds);
    }

    public function testSearchMemoriesDedupesAndKeepsHigherScoringCopy(): void
    {
        $client = $this->buildClient([
            '/collections/user_memories/points/query' => fn () => new MockResponse(
                json_encode([
                    'result' => [
                        'points' => [
                            [
                                'id' => 11111,
                                'score' => 0.72,
                                'payload' => [
                                    '_point_id' => 'mem_1_dup',
                                    'user_id' => 1, 'category' => 'a', 'key' => 'k', 'value' => 'legacy', 'active' => true,
                                ],
                            ],
                            [
                                'id' => QdrantPointId::uuidFor('mem_1_dup'),
                                'score' => 0.91,
                                'payload' => [
                                    '_point_id' => 'mem_1_dup',
                                    'user_id' => 1, 'category' => 'a', 'key' => 'k', 'value' => 'fresh-uuid', 'active' => true,
                                ],
                            ],
                        ],
                    ],
                ]),
                ['http_code' => 200],
            ),
        ]);

        $results = $client->searchMemories(
            queryVector: array_fill(0, 1024, 0.5),
            userId: 1,
            category: null,
            limit: 5,
            minScore: 0.7,
        );

        $this->assertCount(1, $results);
        $this->assertSame('mem_1_dup', $results[0]['id']);
        $this->assertSame(0.91, $results[0]['score'], 'dedup must keep the higher-scoring copy');
        $this->assertSame('fresh-uuid', $results[0]['payload']['value']);
    }

    /**
     * Collections are created lazily on first upsert. Searching one that has
     * never been written to (e.g. a feedback namespace before any feedback
     * exists) must be a silent empty result, not an error-level log entry.
     */
    public function testSearchMemoriesTreatsMissingCollectionAsEmptyWithoutErrorLog(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message];
            }
        };

        $factory = static fn (): MockResponse => new MockResponse(
            json_encode(['status' => ['error' => "Not found: Collection `user_memories_feedback_positive` doesn't exist!"], 'time' => 0.0]),
            ['http_code' => 404],
        );
        $client = new QdrantClientDirect(
            httpClient: new MockHttpClient($factory),
            qdrantUrl: self::QDRANT_URL,
            logger: $logger,
        );

        $results = $client->searchMemories(
            queryVector: array_fill(0, 1024, 0.5),
            userId: 1,
            namespace: 'feedback_positive',
        );

        $this->assertSame([], $results);
        $errorRecords = array_filter($logger->records, static fn (array $r): bool => 'error' === $r['level']);
        $this->assertSame([], array_values($errorRecords), 'missing collection must not be logged as an error');
    }

    public function testSearchRoutingAnchorsTreatsMissingCollectionAsEmptyWithoutErrorLog(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message];
            }
        };

        $factory = static fn (): MockResponse => new MockResponse(
            json_encode(['status' => ['error' => "Not found: Collection `routing_anchors` doesn't exist!"], 'time' => 0.0]),
            ['http_code' => 404],
        );
        $client = new QdrantClientDirect(
            httpClient: new MockHttpClient($factory),
            qdrantUrl: self::QDRANT_URL,
            logger: $logger,
        );

        $results = $client->searchRoutingAnchors(array_fill(0, 1024, 0.5));

        $this->assertSame([], $results);
        $errorRecords = array_filter($logger->records, static fn (array $r): bool => 'error' === $r['level']);
        $this->assertSame([], array_values($errorRecords), 'missing collection must not be logged as an error');
    }

    public function testSearchRoutingAnchorsReturnsBestFirstWithTopicPayload(): void
    {
        $client = $this->buildClient([
            '/points/query' => fn (): MockResponse => new MockResponse(json_encode(['result' => ['points' => [
                ['id' => 'a', 'score' => 0.93, 'payload' => ['_point_id' => 'route_mediamaker_1', 'topic' => 'mediamaker']],
                ['id' => 'b', 'score' => 0.41, 'payload' => ['_point_id' => 'route_general_1', 'topic' => 'general']],
            ]]]), ['http_code' => 200]),
        ]);

        $results = $client->searchRoutingAnchors(array_fill(0, 1024, 0.1), limit: 5);

        $this->assertCount(2, $results);
        $this->assertSame('route_mediamaker_1', $results[0]['id']);
        $this->assertSame(0.93, $results[0]['score']);
        $this->assertSame('mediamaker', $results[0]['payload']['topic']);
        $this->assertSame('general', $results[1]['payload']['topic']);
    }

    public function testUpsertRoutingAnchorUpsertsPointWithDeterministicId(): void
    {
        $calls = [];
        $client = $this->buildClient([
            // ensureRoutingAnchorsCollection: GET collection exists
            '/collections/routing_anchors' => fn (): MockResponse => new MockResponse(
                json_encode(['result' => ['status' => 'green']]),
                ['http_code' => 200]
            ),
            '/collections/routing_anchors/index' => fn (): MockResponse => $this->okEmpty(),
            '/collections/routing_anchors/points' => fn (): MockResponse => $this->okEmpty(),
        ], $calls);

        $client->upsertRoutingAnchor('route_general_1', array_fill(0, 1024, 0.2), ['topic' => 'general', 'intent' => 'chat']);

        $upsertCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => 'PUT' === $c['method'] && str_ends_with($c['path'], '/collections/routing_anchors/points'),
        ));
        $this->assertCount(1, $upsertCalls);
        $this->assertStringContainsString('wait=true', $upsertCalls[0]['query']);

        $body = json_decode((string) $upsertCalls[0]['body'], true);
        $this->assertIsArray($body);
        $point = $body['points'][0];
        $this->assertSame(QdrantPointId::uuidFor('route_general_1'), $point['id']);
        $this->assertSame('general', $point['payload']['topic']);
        $this->assertSame('route_general_1', $point['payload']['_point_id']);
    }

    public function testDeleteRoutingAnchorsExceptScopesBothCountAndDeleteToTheStalePoints(): void
    {
        $calls = [];
        $client = $this->buildClient([
            '/collections/routing_anchors/points/count' => fn (): MockResponse => new MockResponse(
                json_encode(['result' => ['count' => 3]]),
                ['http_code' => 200]
            ),
            '/collections/routing_anchors/points/delete' => fn (): MockResponse => $this->okEmpty(),
        ], $calls);

        $deleted = $client->deleteRoutingAnchorsExcept(['route_general_1', 'route_mediamaker_2']);

        $this->assertSame(3, $deleted);

        $expectedFilter = [
            'must_not' => [
                ['key' => '_point_id', 'match' => ['any' => ['route_general_1', 'route_mediamaker_2']]],
            ],
        ];

        $countBody = json_decode((string) $calls[0]['body'], true);
        $this->assertIsArray($countBody);
        $this->assertSame($expectedFilter, $countBody['filter']);
        $this->assertTrue($countBody['exact'], 'the reported delete count must be exact, not an estimate');

        $deleteCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_ends_with($c['path'], '/points/delete'),
        ));
        $this->assertCount(1, $deleteCalls);
        $this->assertStringContainsString('wait=true', $deleteCalls[0]['query']);
        $deleteBody = json_decode((string) $deleteCalls[0]['body'], true);
        $this->assertIsArray($deleteBody);
        $this->assertSame($expectedFilter, $deleteBody['filter']);
    }

    public function testDeleteRoutingAnchorsExceptSkipsTheDeleteWhenNothingIsStale(): void
    {
        $calls = [];
        $client = $this->buildClient([
            '/collections/routing_anchors/points/count' => fn (): MockResponse => new MockResponse(
                json_encode(['result' => ['count' => 0]]),
                ['http_code' => 200]
            ),
        ], $calls);

        $this->assertSame(0, $client->deleteRoutingAnchorsExcept(['route_general_1']));
        $this->assertSame(
            [],
            array_values(array_filter($calls, static fn (array $c): bool => str_ends_with($c['path'], '/points/delete'))),
        );
    }

    public function testDeleteRoutingAnchorsExceptWithAnEmptyKeepListWipesTheCollection(): void
    {
        $calls = [];
        $client = $this->buildClient([
            '/collections/routing_anchors/points/count' => fn (): MockResponse => new MockResponse(
                json_encode(['result' => ['count' => 7]]),
                ['http_code' => 200]
            ),
            '/collections/routing_anchors/points/delete' => fn (): MockResponse => $this->okEmpty(),
        ], $calls);

        $this->assertSame(7, $client->deleteRoutingAnchorsExcept([]));

        $deleteBody = json_decode((string) $calls[1]['body'], true);
        $this->assertIsArray($deleteBody);
        $this->assertSame([], $deleteBody['filter'], 'an empty keep-list must degrade to the unfiltered wipe');
    }

    public function testUpsertDocumentIssuesAtomicBatchDeleteThenUpsert(): void
    {
        $calls = [];
        $client = $this->buildClient([
            '/collections/user_documents' => fn () => new MockResponse(
                json_encode(['result' => ['status' => 'green']]),
                ['http_code' => 200]
            ),
            '/collections/user_documents/index' => fn () => $this->okEmpty(),
            '/collections/user_documents/points/batch' => fn () => new MockResponse(
                json_encode(['result' => [['status' => 'completed'], ['status' => 'completed']], 'status' => 'ok']),
                ['http_code' => 200]
            ),
        ], $calls);

        $client->upsertDocument(
            pointId: 'doc_1_42_0',
            vector: array_fill(0, 1024, 0.1),
            payload: ['user_id' => 1, 'file_id' => 42, 'group_key' => 'g', 'text' => 't'],
        );

        $batchCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_ends_with($c['path'], '/points/batch'),
        ));
        $this->assertCount(1, $batchCalls);

        $body = json_decode((string) $batchCalls[0]['body'], true);
        $this->assertArrayHasKey('delete', $body['operations'][0]);
        $this->assertArrayHasKey('upsert', $body['operations'][1]);
        $this->assertSame(
            'doc_1_42_0',
            $body['operations'][0]['delete']['filter']['must'][0]['match']['value'],
        );
    }

    public function testDeletingSeveralFilesIsOneDeleteBoundToTheirOwner(): void
    {
        $calls = [];
        $client = $this->buildClient([
            '/points/count' => fn (): MockResponse => new MockResponse(json_encode(['result' => ['count' => 5]]) ?: ''),
            '/points/delete' => fn (): MockResponse => $this->okEmpty(),
        ], $calls);

        self::assertSame(5, $client->deleteDocumentsByFiles(7, [42, 43]));

        $deletes = array_values(array_filter($calls, static fn (array $c): bool => str_ends_with($c['path'], '/points/delete')));
        self::assertCount(1, $deletes);
        self::assertSame([
            ['key' => 'user_id', 'match' => ['value' => 7]],
            ['key' => 'file_id', 'match' => ['any' => [42, 43]]],
        ], json_decode((string) $deletes[0]['body'], true)['filter']['must']);
    }

    public function testADeletionThatFailsIsToldToWhoeverAsksForThat(): void
    {
        $calls = [];
        $client = $this->buildClient([
            '/points/count' => fn (): MockResponse => new MockResponse(json_encode(['result' => ['count' => 5]]) ?: ''),
            '/points/delete' => fn (): MockResponse => new MockResponse('{}', ['http_code' => 500]),
        ], $calls);

        self::assertSame(0, $client->deleteDocumentsByFile(7, 42));
        $this->expectException(\Throwable::class);
        $client->deleteDocumentsByFile(7, 42, orFail: true);
    }

    /** Without a file in the filter the call would reach every chunk of the account. */
    public function testDeletingNoFilesAsksNothing(): void
    {
        $calls = [];

        self::assertSame(0, $this->buildClient([], $calls)->deleteDocumentsByFiles(7, []));
        self::assertSame([], $calls);
    }

    public function testGetGlobalDocumentStatsUsesExactCountForTotal(): void
    {
        $client = $this->buildClient([
            // Authoritative total — the "sum of all vectors of all users".
            '/collections/user_documents/points/count' => fn () => new MockResponse(
                json_encode(['result' => ['count' => 7]]),
                ['http_code' => 200],
            ),
            // Per-user breakdown scroll (single page).
            '/collections/user_documents/points/scroll' => fn () => new MockResponse(
                json_encode(['result' => [
                    'points' => [
                        ['id' => 'a', 'payload' => ['user_id' => 1, 'file_id' => 10]],
                        ['id' => 'b', 'payload' => ['user_id' => 1, 'file_id' => 10]],
                        ['id' => 'c', 'payload' => ['user_id' => 2, 'file_id' => 20]],
                    ],
                    'next_page_offset' => null,
                ]]),
                ['http_code' => 200],
            ),
        ]);

        $stats = $client->getGlobalDocumentStats(10);

        // Total comes from the exact count endpoint, not the scrolled sample.
        $this->assertSame(7, $stats['totalChunks']);
        $this->assertSame(2, $stats['totalUsers']);
        $this->assertSame(2, $stats['totalFiles']);
        $this->assertSame(1, $stats['topUsers'][0]['userId'], 'top user by chunks first');
        $this->assertSame(2, $stats['topUsers'][0]['chunks']);
    }

    public function testTheFilesOfAnAccountAreCountedPageByPageWithoutTheirTexts(): void
    {
        $page = 0;
        $calls = [];
        $client = $this->buildClient([
            '/collections/user_documents/points/scroll' => function () use (&$page): MockResponse {
                ++$page;

                return new MockResponse(json_encode(['result' => [
                    'points' => [
                        ['id' => 'a'.$page, 'payload' => ['user_id' => 1, 'file_id' => 10, 'group_key' => 'A']],
                        ['id' => 'b'.$page, 'payload' => ['user_id' => 1, 'file_id' => 10 + $page, 'group_key' => 'B']],
                    ],
                    'next_page_offset' => $page < 3 ? 'next-'.$page : null,
                ]]), ['http_code' => 200]);
            },
        ], $calls);

        $this->assertSame([
            10 => ['chunks' => 3, 'groupKey' => 'A'],
            11 => ['chunks' => 1, 'groupKey' => 'B'],
            12 => ['chunks' => 1, 'groupKey' => 'B'],
            13 => ['chunks' => 1, 'groupKey' => 'B'],
        ], $client->getFilesWithChunks(1));

        $bodies = array_map(static fn (array $call): array => json_decode((string) $call['body'], true), $calls);
        $this->assertSame([null, 'next-1', 'next-2'], array_map(static fn (array $body): ?string => $body['offset'] ?? null, $bodies));
        foreach ($bodies as $body) {
            $this->assertSame(['user_id', 'file_id', 'group_key'], $body['with_payload']);
            $this->assertSame([['key' => 'user_id', 'match' => ['value' => 1]]], $body['filter']['must']);
        }
    }

    /** No answer is not the same as no files: the file list keeps what it knows. */
    public function testAStoreThatDoesNotAnswerIsNotTakenForAnEmptyOne(): void
    {
        $down = $this->buildClient(['/points/scroll' => static fn (): MockResponse => new MockResponse('busy', ['http_code' => 500])]);
        $missing = $this->buildClient(['/points/scroll' => static fn (): MockResponse => new MockResponse('{"status":{"error":"Not found: Collection `user_documents` doesn\'t exist!"}}', ['http_code' => 404])]);

        $this->assertSame([], $missing->getFilesWithChunks(1), 'Nobody has indexed anything yet.');
        $this->assertSame(0, $down->getDocumentStats(1)['total_chunks'] ?? null);
        $this->expectException(\RuntimeException::class);
        $down->getFilesWithChunks(1);
    }

    public function testGetGlobalDocumentStatsReturnsTotalEvenWhenScrollFails(): void
    {
        // Only the count endpoint is routed; the scroll hits the default 599
        // responder and throws, exercising the graceful-degradation path.
        $client = $this->buildClient([
            '/collections/user_documents/points/count' => fn () => new MockResponse(
                json_encode(['result' => ['count' => 5]]),
                ['http_code' => 200],
            ),
        ]);

        $stats = $client->getGlobalDocumentStats(10);

        $this->assertSame(5, $stats['totalChunks'], 'total must survive a failed per-user scroll');
        $this->assertSame(0, $stats['totalUsers']);
        $this->assertSame(0, $stats['totalFiles']);
        $this->assertSame([], $stats['topUsers']);
    }

    public function testHealthCheckReturnsTrueOn200(): void
    {
        $client = $this->buildClient([
            '/healthz' => fn () => new MockResponse('', ['http_code' => 200]),
            '/collections' => fn () => new MockResponse('{"result":{"collections":[]}}', ['http_code' => 200]),
        ]);

        $this->assertTrue($client->healthCheck());
    }

    public function testHealthCheckReturnsFalseOn503(): void
    {
        $client = $this->buildClient([
            '/healthz' => fn () => new MockResponse('Service Unavailable', ['http_code' => 503]),
        ]);

        $this->assertFalse($client->healthCheck());
    }

    public function testHealthCheckReturnsFalseWhenNotConfigured(): void
    {
        $client = new QdrantClientDirect(
            httpClient: new MockHttpClient([]),
            qdrantUrl: '',
            logger: new NullLogger(),
        );

        $this->assertFalse($client->healthCheck());
        $this->assertFalse($client->isAvailable());
    }

    public function testHealthCheckCachesARealOutage(): void
    {
        $attempts = 0;
        $client = new QdrantClientDirect(
            httpClient: new MockHttpClient(function () use (&$attempts): MockResponse {
                ++$attempts;

                return new MockResponse('nope', ['http_code' => 503]);
            }),
            qdrantUrl: self::QDRANT_URL,
            logger: new NullLogger(),
            cache: new ArrayAdapter(),
        );

        $this->assertFalse($client->healthCheck());
        $this->assertFalse($client->healthCheck());
        $this->assertSame(1, $attempts);
    }

    public function testHealthCheckTimeoutSkipsQdrantOnlyBriefly(): void
    {
        $attempts = 0;
        $cache = new ArrayAdapter();
        $client = new QdrantClientDirect(
            httpClient: new MockHttpClient(function () use (&$attempts): MockResponse {
                ++$attempts;
                if (1 === $attempts) {
                    throw new TimeoutException('Idle timeout reached for "http://localhost:6333/healthz".');
                }

                return new MockResponse('', ['http_code' => 200]);
            }),
            qdrantUrl: self::QDRANT_URL,
            logger: new NullLogger(),
            cache: $cache,
        );

        $this->assertFalse($client->healthCheck(), 'a hung Qdrant must not be called for this request');
        $this->assertFalse($client->healthCheck(), 'nor for the next few seconds');
        $this->assertSame(1, $attempts);

        $expiries = (new \ReflectionProperty(ArrayAdapter::class, 'expiries'))->getValue($cache);
        $expiry = $expiries['qdrant.health.'.sha1(self::QDRANT_URL)] ?? null;
        $this->assertIsFloat($expiry);
        $this->assertLessThanOrEqual(5.5, $expiry - microtime(true), 'a timeout must not be cached like an outage');
    }

    public function testRefreshHealthReplacesACachedNegative(): void
    {
        $attempts = 0;
        $client = new QdrantClientDirect(
            httpClient: new MockHttpClient(function () use (&$attempts): MockResponse {
                ++$attempts;

                return 1 === $attempts
                    ? new MockResponse('busy', ['http_code' => 503])
                    : new MockResponse('', ['http_code' => 200]);
            }),
            qdrantUrl: self::QDRANT_URL,
            logger: new NullLogger(),
            cache: new ArrayAdapter(),
        );

        $this->assertFalse($client->isAvailable());
        $this->assertTrue($client->refreshHealth());
        $this->assertTrue($client->isAvailable(), 'the fresh result replaces the cached negative');
        // First probe is healthz 503. The fresh probe is healthz 200 and then
        // /collections, because healthz stays open when Qdrant requires a key.
        $this->assertSame(3, $attempts);
    }

    public function testCollectionNameGettersExposeConfiguredNames(): void
    {
        $client = new QdrantClientDirect(
            httpClient: new MockHttpClient([]),
            qdrantUrl: 'http://x',
            logger: new NullLogger(),
            memoriesCollection: 'custom_mem',
            documentsCollection: 'custom_doc',
            digestsCollection: 'custom_dig',
            routingAnchorsCollection: 'custom_anchors',
        );

        $this->assertSame('custom_mem', $client->getMemoriesCollection());
        $this->assertSame('custom_doc', $client->getDocumentsCollection());
        $this->assertSame('custom_dig', $client->getDigestsCollection());
        $this->assertSame('custom_anchors', $client->getRoutingAnchorsCollection());
        $this->assertSame('http://x', $client->getQdrantUrl());
    }

    public function testScrollDigestsPagesWithAUserFilter(): void
    {
        $calls = [];
        $page = 0;
        $client = $this->buildClient([
            '/collections/user_message_digests/points/scroll' => function () use (&$page): MockResponse {
                ++$page;
                if (1 === $page) {
                    return new MockResponse(
                        (string) json_encode([
                            'result' => [
                                'points' => [[
                                    'id' => 'uuid-1',
                                    'payload' => [
                                        '_point_id' => 'dig_7_11',
                                        'user_id' => 7,
                                        'message_id' => 100,
                                    ],
                                ]],
                                'next_page_offset' => 'offset-2',
                            ],
                        ]),
                        ['http_code' => 200],
                    );
                }

                return new MockResponse(
                    (string) json_encode([
                        'result' => [
                            'points' => [[
                                'id' => 'uuid-2',
                                'payload' => [
                                    '_point_id' => 'dig_7_22',
                                    'user_id' => 7,
                                    'message_id' => 200,
                                ],
                            ]],
                            'next_page_offset' => null,
                        ],
                    ]),
                    ['http_code' => 200],
                );
            },
        ], $calls);

        $points = $client->scrollDigests(7);

        $this->assertSame(['dig_7_11', 'dig_7_22'], array_column($points, 'id'));
        $this->assertCount(2, $calls);

        $first = json_decode((string) $calls[0]['body'], true);
        $this->assertIsArray($first);
        $this->assertSame('user_id', $first['filter']['must'][0]['key']);
        $this->assertSame(7, $first['filter']['must'][0]['match']['value']);
        $this->assertArrayNotHasKey('offset', $first);
        $this->assertFalse($first['with_vector']);

        $second = json_decode((string) $calls[1]['body'], true);
        $this->assertIsArray($second);
        $this->assertSame('offset-2', $second['offset']);
    }

    public function testScrollDigestsReturnsEmptyWhenTheCollectionIsMissing(): void
    {
        $client = $this->buildClient([
            '/collections/user_message_digests/points/scroll' => fn () => new MockResponse(
                (string) json_encode(['status' => ['error' => "Collection `user_message_digests` doesn't exist"]]),
                ['http_code' => 404],
            ),
        ]);

        $this->assertSame([], $client->scrollDigests(7));
    }

    public function testDeleteDigestsMatchesLogicalIdsInBatches(): void
    {
        $calls = [];
        $client = $this->buildClient([
            '/collections/user_message_digests/points/delete' => fn () => $this->okEmpty(),
        ], $calls);

        $pointIds = [];
        for ($i = 1; $i <= 101; ++$i) {
            $pointIds[] = 'dig_7_'.$i;
        }
        $client->deleteDigests($pointIds);

        $deleteCalls = array_values(array_filter(
            $calls,
            static fn (array $call): bool => str_ends_with($call['path'], '/points/delete'),
        ));
        $this->assertCount(2, $deleteCalls, '101 ids must be two batches of the client limit, not one call per point');
        $this->assertStringContainsString('wait=true', $deleteCalls[0]['query']);

        $first = json_decode((string) $deleteCalls[0]['body'], true);
        $second = json_decode((string) $deleteCalls[1]['body'], true);
        $this->assertIsArray($first);
        $this->assertIsArray($second);
        $this->assertArrayNotHasKey('points', $first);
        $this->assertSame('_point_id', $first['filter']['must'][0]['key']);
        $this->assertCount(100, $first['filter']['must'][0]['match']['any']);
        $this->assertSame('dig_7_1', $first['filter']['must'][0]['match']['any'][0]);
        $this->assertSame('dig_7_100', $first['filter']['must'][0]['match']['any'][99]);
        $this->assertSame(['dig_7_101'], $second['filter']['must'][0]['match']['any']);
    }

    public function testDeleteDigestsSkipsEmptyInput(): void
    {
        $calls = [];
        $client = $this->buildClient([], $calls);

        $client->deleteDigests([]);
        $client->deleteDigests(['']);

        $this->assertSame([], $calls);
    }

    public function testDeleteDigestsTreatsAMissingCollectionAsSuccess(): void
    {
        $client = $this->buildClient([
            '/collections/user_message_digests/points/delete' => fn () => new MockResponse(
                (string) json_encode(['status' => ['error' => "Collection `user_message_digests` doesn't exist"]]),
                ['http_code' => 404],
            ),
        ]);

        $client->deleteDigests(['dig_7_1', 'dig_7_2']);
        $this->addToAssertionCount(1);
    }

    public function testDeleteDigestsThrowsWhenQdrantRejectsTheBatch(): void
    {
        $client = $this->buildClient([
            '/collections/user_message_digests/points/delete' => fn () => new MockResponse('nope', ['http_code' => 500]),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to delete digest points');
        $client->deleteDigests(['dig_7_1']);
    }

    public function testScrollAllMemoriesForReindexNotesWhenCollectionIsMissing(): void
    {
        $logger = new RecordingLogger();
        $client = $this->buildClient([
            '/collections/user_memories/points/scroll' => fn () => new MockResponse(
                (string) json_encode(['status' => ['error' => "Not found: Collection `user_memories` doesn't exist!"]]),
                ['http_code' => 404],
            ),
        ], logger: $logger);

        $this->assertSame([], $client->scrollAllMemoriesForReindex());
        $this->assertSame([['notice', 'Memories not yet created']], $logger->records);
    }

    public function testScrollAllMemoriesForReindexStillLogsWhenQdrantFails(): void
    {
        $logger = new RecordingLogger();
        $client = $this->buildClient([
            '/collections/user_memories/points/scroll' => fn () => new MockResponse('nope', ['http_code' => 500]),
        ], logger: $logger);

        $this->assertSame([], $client->scrollAllMemoriesForReindex());
        $this->assertSame([['error', 'Failed to scroll all memories for reindex']], $logger->records);
    }

    public function testScrollMemoriesNotesWhenCollectionIsMissing(): void
    {
        $logger = new RecordingLogger();
        $client = $this->buildClient([
            '/collections/user_memories/points/scroll' => fn () => new MockResponse(
                (string) json_encode(['status' => ['error' => "Not found: Collection `user_memories` doesn't exist!"]]),
                ['http_code' => 404],
            ),
        ], logger: $logger);

        $this->assertSame([], $client->scrollMemories(1));
        $this->assertSame([['notice', 'Memories not yet created']], $logger->records);
    }

    public function testTheApiKeyIsSentOnMemoryWritesAndDocumentSearch(): void
    {
        $key = 'qdrant-test-key-not-for-logs';
        $headers = [];
        $client = $this->recordingClient($headers, $key, static fn (): MockResponse => new MockResponse(
            (string) json_encode(['result' => ['points' => [], 'status' => 'green']]),
            ['http_code' => 200],
        ));

        $client->searchDocuments([0.1], 7);
        $client->upsertMemory('mem_1_1', [0.1], ['user_id' => 1]);

        self::assertNotEmpty($headers);
        foreach ($headers as $sent) {
            self::assertSame($key, self::headerValue($sent, 'api-key'), 'every Qdrant request must carry the api-key header');
        }
    }

    public function testAnEmptyApiKeyLeavesRequestsUnchanged(): void
    {
        $headers = [];
        $client = $this->recordingClient($headers, '', static function (string $path): MockResponse {
            if (str_ends_with($path, '/healthz') || '/collections' === $path) {
                return new MockResponse('{"result":{"collections":[]}}', ['http_code' => 200]);
            }

            return new MockResponse('unexpected '.$path, ['http_code' => 500]);
        });

        self::assertTrue($client->healthCheck());
        self::assertNull($client->unavailableReason());
        self::assertNotEmpty($headers);
        foreach ($headers as $sent) {
            self::assertNull(self::headerValue($sent, 'api-key'));
        }
    }

    public function testAWrongApiKeyIsAClearErrorAndTheKeyIsNotInTheMessage(): void
    {
        $key = 'qdrant-test-key-not-for-logs';
        $headers = [];
        $client = $this->recordingClient($headers, $key, static function (string $path): MockResponse {
            if (str_ends_with($path, '/healthz')) {
                return new MockResponse('healthz check passed', ['http_code' => 200]);
            }

            return new MockResponse('Invalid API key or JWT '.$path, ['http_code' => 401]);
        });

        self::assertFalse($client->healthCheck());
        $reason = $client->unavailableReason();
        self::assertIsString($reason);
        self::assertStringContainsString('rejected the API key', $reason);
        self::assertStringNotContainsString($key, $reason);
        self::assertSame($key, self::headerValue($headers[0], 'api-key'));
    }

    public function testAMissingApiKeyAgainstAProtectedQdrantNamesTheSetting(): void
    {
        $headers = [];
        $client = $this->recordingClient($headers, '', static function (string $path): MockResponse {
            if (str_ends_with($path, '/healthz')) {
                return new MockResponse('healthz check passed', ['http_code' => 200]);
            }

            return new MockResponse('Must provide an API key or an Authorization bearer token', ['http_code' => 401]);
        });

        self::assertFalse($client->healthCheck());
        self::assertStringContainsString('Set QDRANT_API_KEY', (string) $client->unavailableReason());
        self::assertNull(self::headerValue($headers[0], 'api-key'));
    }

    /**
     * @param list<mixed>                   $headers
     * @param callable(string):MockResponse $response
     */
    private function recordingClient(array &$headers, string $apiKey, callable $response): QdrantClientDirect
    {
        return new QdrantClientDirect(
            httpClient: new MockHttpClient(function (string $method, string $url, array $options) use (&$headers, $response): MockResponse {
                $headers[] = $options['headers'] ?? [];

                return $response((string) (parse_url($url, \PHP_URL_PATH) ?? ''));
            }),
            qdrantUrl: self::QDRANT_URL,
            logger: new NullLogger(),
            qdrantApiKey: $apiKey,
        );
    }

    private static function headerValue(mixed $headers, string $name): ?string
    {
        if (!is_array($headers)) {
            return null;
        }

        $needle = strtolower($name);
        foreach ($headers as $key => $value) {
            if (is_string($key) && strtolower($key) === $needle) {
                return is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
            }
            if (is_int($key) && is_string($value)) {
                $parts = explode(':', $value, 2);
                if (2 === count($parts) && strtolower(trim($parts[0])) === $needle) {
                    return trim($parts[1]);
                }
            }
        }

        return null;
    }

    /** Before the first document there is no collection, so there is nothing of a file to delete. */
    public function testNothingIsDeletedWhereNobodyHasIndexedADocument(): void
    {
        $client = $this->buildClient(['/points/count' => static fn () => new MockResponse(
            (string) json_encode(['status' => ['error' => "Not found: Collection `user_documents` doesn't exist!"]]),
            ['http_code' => 404],
        )]);

        self::assertSame(0, $client->deleteDocumentsByFile(7, 9, orFail: true));
    }

    public function testEntriesThatCouldNotBeDeletedAreAnErrorForWhoAsksForIt(): void
    {
        $client = $this->buildClient(['/points/count' => static fn () => new MockResponse('{}', ['http_code' => 503])]);
        self::assertSame(0, $client->deleteDocumentsByFile(7, 9));

        $this->expectException(\RuntimeException::class);
        $client->deleteDocumentsByFile(7, 9, orFail: true);
    }
}

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{0: string, 1: string}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message];
    }
}
