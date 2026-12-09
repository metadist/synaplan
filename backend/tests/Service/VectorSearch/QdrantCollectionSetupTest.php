<?php

declare(strict_types=1);

namespace App\Tests\Service\VectorSearch;

use App\Service\VectorSearch\QdrantApiKey;
use App\Service\VectorSearch\QdrantCollectionSetup;
use App\Service\VectorSearch\QdrantRest;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class QdrantCollectionSetupTest extends TestCase
{
    private const VECTORS = ['size' => 4, 'distance' => 'Cosine'];
    private const INDEXES = ['user_id' => 'integer', '_point_id' => 'keyword'];

    /** @var list<string> */
    private array $calls = [];

    /**
     * @param array<string, int|\Closure(): MockResponse> $routes "METHOD /path-suffix" => status or response
     */
    private function collections(array $routes): QdrantCollectionSetup
    {
        $factory = function (string $method, string $url) use ($routes): MockResponse {
            $path = (string) parse_url($url, \PHP_URL_PATH);
            $this->calls[] = $method.' '.$path;
            foreach ($routes as $route => $answer) {
                [$routeMethod, $suffix] = explode(' ', $route, 2);
                if ($routeMethod === $method && str_ends_with($path, $suffix)) {
                    return $answer instanceof \Closure ? $answer() : self::answer($answer);
                }
            }

            return self::answer(200);
        };

        return new QdrantCollectionSetup(
            new QdrantRest(new MockHttpClient($factory), 'http://qdrant.test', new QdrantApiKey('')),
            new NullLogger(),
        );
    }

    private static function answer(int $status, string $error = ''): MockResponse
    {
        $body = 200 === $status
            ? ['result' => true, 'status' => 'ok']
            : ['status' => ['error' => $error]];

        return new MockResponse((string) json_encode($body), ['http_code' => $status]);
    }

    public function testCreatesAMissingCollectionWithItsIndexesOnce(): void
    {
        $setup = $this->collections(['GET /collections/digests' => 404]);

        $setup->ensure('digests', self::VECTORS, self::INDEXES, 'digests');
        $setup->ensure('digests', self::VECTORS, self::INDEXES, 'digests');

        self::assertSame([
            'GET /collections/digests',
            'PUT /collections/digests',
            'PUT /collections/digests/index',
            'PUT /collections/digests/index',
        ], $this->calls);
    }

    public function testARequestThatLosesTheCreateRaceGoesOn(): void
    {
        $lookups = 0;
        $setup = $this->collections([
            'GET /collections/digests' => static function () use (&$lookups): MockResponse {
                return self::answer(1 === ++$lookups ? 404 : 200);
            },
            'PUT /collections/digests' => static fn (): MockResponse => self::answer(
                409,
                'Wrong input: Collection `digests` already exists!',
            ),
        ]);

        $setup->ensure('digests', self::VECTORS, self::INDEXES, 'digests');
        $setup->ensure('digests', self::VECTORS, self::INDEXES, 'digests');

        self::assertSame([
            'GET /collections/digests',
            'PUT /collections/digests',
            'GET /collections/digests',
            'PUT /collections/digests/index',
            'PUT /collections/digests/index',
        ], $this->calls, 'the loser finds the collection, adds the indexes and does not ask again');
    }

    public function testARefusedCreateIsAFailureWhileTheCollectionIsStillMissing(): void
    {
        $setup = $this->collections([
            'GET /collections/digests' => 404,
            'PUT /collections/digests' => static fn (): MockResponse => self::answer(
                400,
                'Wrong input: an alias with this name already exists',
            ),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400');

        $setup->ensure('digests', self::VECTORS, self::INDEXES, 'digests');
    }

    public function testAnExistingCollectionOnlyGetsItsIndexes(): void
    {
        $setup = $this->collections(['PUT /collections/digests/index' => 500]);

        $setup->ensure('digests', self::VECTORS, self::INDEXES, 'digests');

        self::assertSame([
            'GET /collections/digests',
            'PUT /collections/digests/index',
            'PUT /collections/digests/index',
        ], $this->calls, 'an index that cannot be added does not fail the write');
    }

    public function testAnyOtherCreateFailureIsThrownAndRetriedNextTime(): void
    {
        $setup = $this->collections([
            'GET /collections/digests' => 404,
            'PUT /collections/digests' => 500,
        ]);

        try {
            $setup->ensure('digests', self::VECTORS, self::INDEXES, 'digests');
            self::fail('a failed create must throw');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('HTTP 500', $e->getMessage());
        }

        $this->calls = [];
        try {
            $setup->ensure('digests', self::VECTORS, self::INDEXES, 'digests');
        } catch (\RuntimeException) {
        }
        self::assertSame(
            ['GET /collections/digests', 'PUT /collections/digests', 'GET /collections/digests'],
            $this->calls,
        );
    }

    public function testRecreateDropsCreatesAndIndexes(): void
    {
        $setup = $this->collections([]);

        $setup->recreate('memories', self::VECTORS, self::INDEXES);
        $setup->ensure('memories', self::VECTORS, self::INDEXES, 'memories');

        self::assertSame([
            'DELETE /collections/memories',
            'PUT /collections/memories',
            'PUT /collections/memories/index',
            'PUT /collections/memories/index',
        ], $this->calls);
    }
}
