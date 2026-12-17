<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\Hetzner;

use App\AI\Exception\ProviderException;
use App\AI\Provider\Hetzner\HetznerEmbeddings;
use App\AI\Provider\Hetzner\HetznerFailure;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HetznerEmbeddingsTest extends TestCase
{
    private const URL = 'https://inference.hetzner.com/v1/embeddings';

    public function testOneTextIsSentAsAStringAndComesBackAsFloats(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return $this->ok([[0, [1, 0.5]]], 3);
        });

        $result = $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m3', ['hallo']);

        self::assertSame([[1.0, 0.5]], $result['embeddings']);
        self::assertSame(['prompt_tokens' => 3, 'total_tokens' => 3], $result['usage']);
        self::assertCount(1, $requests);
        self::assertSame('POST', $requests[0][0]);
        self::assertSame(self::URL, $requests[0][1]);
        self::assertContains('Authorization: Bearer fake-key', $requests[0][2]['headers']);
        self::assertSame(['model' => 'BAAI/bge-m3', 'input' => 'hallo', 'encoding_format' => 'float'], json_decode($requests[0][2]['body'], true));
    }

    public function testResultsFollowTheIndexNotTheWireOrder(): void
    {
        $http = new MockHttpClient($this->ok([[1, [2.0]], [0, [1.0]]], 4));

        self::assertSame([[1.0], [2.0]], $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m3', ['a', 'b'])['embeddings']);
    }

    public function testManyTextsGoUpInBatchesOfSixtyFour(): void
    {
        $sizes = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$sizes): MockResponse {
            $input = json_decode($options['body'], true)['input'];
            $sizes[] = count($input);

            return $this->ok(array_map(static fn (int $i): array => [$i, [0.0]], array_keys($input)), count($input));
        });

        $result = $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m3', array_fill(0, 130, 'x'));

        self::assertSame([64, 64, 2], $sizes);
        self::assertCount(130, $result['embeddings']);
        self::assertSame(130, $result['usage']['prompt_tokens']);
    }

    public function testARateLimitFailsAtOnceWithItsWait(): void
    {
        $http = new MockHttpClient(new MockResponse('rate limit exceeded', ['http_code' => 429, 'response_headers' => ['Retry-After' => '2']]));

        try {
            $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m3', ['x']);
            self::fail('expected a provider exception');
        } catch (ProviderException $e) {
            self::assertSame(HetznerFailure::CODE_RATE_LIMIT, $e->getContext()['error_code'] ?? null);
            self::assertSame(2, $e->getContext()['retry_after'] ?? null);
            self::assertSame(429, $e->getUpstreamStatus());
        }
        self::assertSame(1, $http->getRequestsCount(), 'a web request does not wait');
    }

    public function testARateLimitWithoutAWaitLeavesItOut(): void
    {
        $http = new MockHttpClient(new MockResponse('rate limit exceeded', ['http_code' => 429]));

        try {
            $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m3', ['x']);
            self::fail('expected a provider exception');
        } catch (ProviderException $e) {
            self::assertArrayNotHasKey('retry_after', $e->getContext());
        }
    }

    public function testTheSpendingCapIsNamed(): void
    {
        $http = new MockHttpClient(new MockResponse('ResourceExhausted - token limit exceeded', ['http_code' => 429]));

        try {
            $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m3', ['x']);
            self::fail('expected a provider exception');
        } catch (ProviderException $e) {
            self::assertSame(HetznerFailure::CODE_SPENDING_CAP, $e->getContext()['error_code'] ?? null);
        }
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testAnUnknownModelIsNamed(): void
    {
        $http = new MockHttpClient(new MockResponse('inference error: Unauthorized - unauthorized', ['http_code' => 401]));

        try {
            $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m9', ['x']);
            self::fail('expected a provider exception');
        } catch (ProviderException $e) {
            self::assertSame(HetznerFailure::CODE_UNKNOWN_MODEL, $e->getContext()['error_code'] ?? null);
            self::assertStringContainsString('BAAI/bge-m9', $e->getMessage());
        }
    }

    public function testABadTokenIsNamed(): void
    {
        $http = new MockHttpClient(new MockResponse('unauthorized', ['http_code' => 401]));

        try {
            $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m3', ['x']);
            self::fail('expected a provider exception');
        } catch (ProviderException $e) {
            self::assertSame(HetznerFailure::CODE_BAD_TOKEN, $e->getContext()['error_code'] ?? null);
            self::assertStringNotContainsString('fake-key', $e->getMessage());
        }
    }

    public function testANetworkErrorIsAProviderFailure(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host']));

        try {
            $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m3', ['x']);
            self::fail('expected a provider exception');
        } catch (ProviderException $e) {
            self::assertSame(502, $e->getUpstreamStatus());
            self::assertStringNotContainsString('fake-key', $e->getMessage());
        }
    }

    public function testAnAnswerThatIsNotJsonIsAProviderFailure(): void
    {
        $http = new MockHttpClient(new MockResponse('<html>gateway</html>', ['response_headers' => ['Content-Type' => 'text/html']]));

        $this->expectException(ProviderException::class);
        $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m3', ['x']);
    }

    public function testAShortAnswerIsAnError(): void
    {
        $http = new MockHttpClient($this->ok([[0, [1.0]]], 2));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('1 embeddings for 2 texts');
        $this->embeddings($http)->embed('fake-key', 'BAAI/bge-m3', ['a', 'b']);
    }

    private function embeddings(MockHttpClient $http): HetznerEmbeddings
    {
        return new HetznerEmbeddings(self::URL, $http);
    }

    /**
     * @param list<array{int, list<float|int>}> $rows index and vector
     */
    private function ok(array $rows, int $tokens): MockResponse
    {
        return new MockResponse((string) json_encode([
            'object' => 'list',
            'data' => array_map(static fn (array $row): array => ['object' => 'embedding', 'index' => $row[0], 'embedding' => $row[1]], $rows),
            'model' => 'BAAI/bge-m3',
            'usage' => ['prompt_tokens' => $tokens, 'total_tokens' => $tokens],
        ]), ['response_headers' => ['Content-Type' => 'application/json']]);
    }
}
