<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Library;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ProviderKeyStore;
use App\AI\Library\ListingFetcher;
use App\AI\Library\ProviderConnection;
use App\AI\Library\SourceListingCache;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Fixtures and doubles shared by the model source tests. The lists under
 * `tests/Fixtures/ModelSources` are trimmed reads of 2026-12-09 (W1–W3)
 * and hold no account data.
 */
trait LibraryTestKit
{
    /** @var list<array{method: string, url: string, headers: list<string>, max_duration: mixed}> */
    private array $requests = [];

    private static function fixture(string $name): string
    {
        $body = file_get_contents(dirname(__DIR__, 3).'/Fixtures/ModelSources/'.$name);
        self::assertIsString($body);

        return $body;
    }

    /**
     * A fetcher that answers each URL from the map: a fixture file name
     * (`*.json`), a JSON body, or an HTTP status for an error. Every request
     * is recorded.
     *
     * @param array<string, string|int> $answers URL => fixture name, body or status
     */
    private function fetcher(array $answers): ListingFetcher
    {
        return new ListingFetcher(new MockHttpClient(function (string $method, string $url, array $options) use ($answers): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? [], 'max_duration' => $options['max_duration'] ?? null];
            $answer = $answers[$url] ?? 404;

            if (is_int($answer)) {
                return new MockResponse('{"error":"unavailable"}', ['http_code' => $answer]);
            }

            return new MockResponse(str_ends_with($answer, '.json') ? self::fixture($answer) : $answer, ['http_code' => 200]);
        }));
    }

    private function listingCache(?MockClock $clock = null): SourceListingCache
    {
        return new SourceListingCache(new ArrayAdapter(), $clock ?? new MockClock('2026-12-09 12:00:00'), new NullLogger());
    }

    private function keyStore(?string $key = null, bool $configured = true): ProviderKeyStore
    {
        $keys = $this->createStub(ProviderKeyStore::class);
        $keys->method('supports')->willReturn(true);
        $keys->method('getKey')->willReturn($key);
        $keys->method('getStatus')->willReturn(['configured' => $configured, 'source' => $configured ? 'env' : 'none', 'origin' => null, 'maskedKey' => '', 'hasSecret' => false]);

        return $keys;
    }

    private function connection(bool $configured = true): ProviderConnection
    {
        return new ProviderConnection(ProviderCatalog::builtIn(), $this->keyStore(null, $configured));
    }

    /**
     * @return list<string>
     */
    private function requestedUrls(): array
    {
        return array_column($this->requests, 'url');
    }
}
