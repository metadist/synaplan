<?php

declare(strict_types=1);

namespace App\Tests\Unit\Plug;

use App\AI\Credential\ProviderKeyStore;
use App\AI\Service\AiFacade;
use App\Entity\Model;
use App\Plug\PlugConfigService;
use App\Plug\PlugKeyStore;
use App\Plug\WebSearch\Adapter\ExaAdapter;
use App\Plug\WebSearch\Adapter\FirecrawlAdapter;
use App\Plug\WebSearch\Adapter\PerplexityAdapter;
use App\Plug\WebSearch\Adapter\SearxngAdapter;
use App\Plug\WebSearch\Adapter\SpecStreamAdapter;
use App\Plug\WebSearch\Adapter\TavilyAdapter;
use App\Plug\WebSearch\Adapter\YouComAdapter;
use App\Plug\WebSearch\Client\ExaClient;
use App\Plug\WebSearch\Client\FirecrawlClient;
use App\Plug\WebSearch\Client\PerplexitySearchClient;
use App\Plug\WebSearch\Client\SearxngClient;
use App\Plug\WebSearch\Client\SpecStreamClient;
use App\Plug\WebSearch\Client\TavilyClient;
use App\Plug\WebSearch\Client\YouComClient;
use App\Plug\WebSearch\WebSearchQuery;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Tests\Support\CatalogKeyModels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WebSearchAdapterContractTest extends TestCase
{
    public function testSearxngMapsFixtureTitles(): void
    {
        $adapter = new SearxngAdapter($this->searxngClient());
        $set = $adapter->search(new WebSearchQuery('synaplan'));

        $this->assertSame('Synaplan', $set->results[0]['title'] ?? null);
        $this->assertTrue($adapter->capabilities()->language);
        $this->assertTrue($adapter->health()->available);
    }

    public function testTavilyMapsFixtureTitles(): void
    {
        $adapter = new TavilyAdapter($this->tavilyClient());
        $set = $adapter->search(new WebSearchQuery('synaplan'));

        $this->assertSame('Synaplan', $set->results[0]['title'] ?? null);
        $this->assertTrue($adapter->capabilities()->fullContent);
        $this->assertTrue($adapter->health()->available);
    }

    public function testExaMapsFixtureTitles(): void
    {
        $adapter = new ExaAdapter($this->exaClient(), $this->plugConfig());
        $set = $adapter->search(new WebSearchQuery('synaplan'));

        $this->assertSame('Synaplan', $set->results[0]['title'] ?? null);
        $this->assertTrue($adapter->capabilities()->siteFilter);
    }

    public function testFirecrawlPutsMarkdownInContent(): void
    {
        $adapter = new FirecrawlAdapter($this->firecrawlClient(), $this->plugConfig());
        $set = $adapter->search(new WebSearchQuery('synaplan'));

        $this->assertSame('Synaplan', $set->results[0]['title'] ?? null);
        $this->assertStringContainsString('Open-source', (string) ($set->results[0]['content'] ?? ''));
        $this->assertTrue($adapter->capabilities()->fullContent);
    }

    public function testPerplexityMapsFixtureAndSkipsAnswerWhenUnbound(): void
    {
        $adapter = new PerplexityAdapter(
            $this->perplexityClient(),
            $this->emptyConfigRepo(),
            $this->createStub(ModelRepository::class),
            new NullLogger(),
        );
        $set = $adapter->search(new WebSearchQuery('synaplan', [], true));

        $this->assertSame('Synaplan', $set->results[0]['title'] ?? null);
        $this->assertNull($set->answer);
        $this->assertTrue($adapter->capabilities()->answer);
    }

    /**
     * The WEBANSWER binding names the row on this install: an id as it is,
     * a catalog key wherever that model sits. Here Sonar sits at 900 and
     * another model holds the id the catalog gives Sonar.
     */
    #[DataProvider('webAnswerBindings')]
    public function testPerplexityAnswersWithTheRowTheBindingNamesOnThisInstall(string $stored): void
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => 'WEBANSWER' === $setting ? $stored : null,
        );
        $models = $this->createStub(ModelRepository::class);
        $models->method('findIdByCatalogKey')->willReturnCallback(
            static fn (string $key): ?int => 'perplexity:sonar:chat' === $key ? 900 : null,
        );
        $models->method('find')->willReturnCallback(static fn (int $id): ?Model => match ($id) {
            900 => (new Model())->setService('Perplexity')->setProviderId('sonar')->setTag('chat'),
            342 => (new Model())->setService('Perplexity')->setProviderId('sonar-holder')->setTag('chat'),
            default => null,
        });
        $ai = $this->createMock(AiFacade::class);
        $ai->expects($this->once())->method('chat')
            ->with($this->anything(), null, $this->callback(static fn (array $options): bool => 'sonar' === $options['model']))
            ->willReturn(['content' => 'Synaplan is a platform.']);

        $adapter = new PerplexityAdapter(
            $this->perplexityClient(),
            $config,
            CatalogKeyModels::storedReferences($models),
            new NullLogger(),
            $ai,
        );
        $set = $adapter->search(new WebSearchQuery('synaplan', [], true));

        $this->assertSame('Synaplan is a platform.', $set->answer?->text);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function webAnswerBindings(): iterable
    {
        yield 'the id on this install' => ['900'];
        yield 'the catalog key' => ['perplexity:sonar:chat'];
    }

    /**
     * A retired row is not asked: the search keeps its results and returns
     * no written answer. Both Sonar rows are retired in the catalog, so this
     * is what an install with a WEBANSWER binding gets after the retirement
     * is applied to its row.
     */
    #[DataProvider('webAnswerBindings')]
    public function testPerplexityGivesNoAnswerFromARetiredRow(string $stored): void
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => 'WEBANSWER' === $setting ? $stored : null,
        );
        $models = $this->createStub(ModelRepository::class);
        $models->method('findIdByCatalogKey')->willReturnCallback(
            static fn (string $key): ?int => 'perplexity:sonar:chat' === $key ? 900 : null,
        );
        $models->method('find')->willReturnCallback(static fn (int $id): ?Model => 900 === $id
            ? (new Model())->setService('Perplexity')->setProviderId('sonar')->setTag('chat')
                ->setRetiredOn(new \DateTimeImmutable('2026-09-27'))
            : null);
        $ai = $this->createMock(AiFacade::class);
        $ai->expects($this->never())->method('chat');

        $adapter = new PerplexityAdapter(
            $this->perplexityClient(),
            $config,
            CatalogKeyModels::storedReferences($models),
            new NullLogger(),
            $ai,
        );
        $set = $adapter->search(new WebSearchQuery('synaplan', [], true));

        $this->assertSame('Synaplan', $set->results[0]['title'] ?? null);
        $this->assertNull($set->answer);
    }

    public function testSpecstreamMapsFixtureTitlesAndAnswer(): void
    {
        $adapter = new SpecStreamAdapter($this->specstreamClient(), $this->plugConfig());
        $set = $adapter->search(new WebSearchQuery('synaplan', [], true));

        $this->assertSame('Synaplan', $set->results[0]['title'] ?? null);
        $this->assertSame('https://www.synaplan.com/', $set->results[0]['url'] ?? null);
        $this->assertSame('2026-09-01', $set->results[0]['age'] ?? null);
        $this->assertStringContainsString('open-source AI knowledge platform', (string) ($set->results[0]['content'] ?? ''));
        $this->assertSame('Synaplan is an open-source AI knowledge platform.', $set->answer?->text);
        $this->assertTrue($adapter->capabilities()->freshness);
        $this->assertTrue($adapter->capabilities()->country);
        $this->assertTrue($adapter->capabilities()->language);
        $this->assertTrue($adapter->capabilities()->siteFilter);
        $this->assertTrue($adapter->capabilities()->fullContent);
        $this->assertTrue($adapter->capabilities()->answer);
        $this->assertTrue($adapter->health()->available);
    }

    public function testYoucomMapsFixtureTitlesWithoutAKey(): void
    {
        $adapter = new YouComAdapter($this->youComClient(withKey: false));
        $set = $adapter->search(new WebSearchQuery('synaplan'));

        $this->assertSame('Synaplan', $set->results[0]['title'] ?? null);
        $this->assertSame('https://www.synaplan.com/', $set->results[0]['url'] ?? null);
        $this->assertTrue($adapter->health()->available);
        $this->assertFalse($adapter->capabilities()->answer);
        $this->assertFalse($set->meta['keyed'] ?? true);
    }

    public function testYoucomMapsFixtureTitlesWithAStoredKey(): void
    {
        $adapter = new YouComAdapter($this->youComClient(withKey: true));
        $set = $adapter->search(new WebSearchQuery('synaplan'));

        $this->assertSame('Synaplan', $set->results[0]['title'] ?? null);
        $this->assertTrue($set->meta['keyed'] ?? false);
    }

    public function testYoucomQuotaErrorIsExplicit(): void
    {
        $http = new MockHttpClient([new MockResponse('quota', ['http_code' => 429])]);
        $adapter = new YouComAdapter(new YouComClient($http, $this->plugKeysEmpty(), $this->plugConfig()));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('You.com free search quota was reached');
        $adapter->search(new WebSearchQuery('synaplan'));
    }

    public function testExaGarbageKeyIsUnavailableOnProbe(): void
    {
        $http = new MockHttpClient([new MockResponse('unauthorized', ['http_code' => 401])]);
        $adapter = new ExaAdapter(
            new ExaClient($http, $this->plugKeys('exa'), $this->plugConfig()),
            $this->plugConfig(),
        );

        self::assertTrue($adapter->health()->available, 'A stored key is still configured');
        $probed = $adapter->probe();
        self::assertFalse($probed->available);
        self::assertStringContainsString('401', (string) $probed->reason);
    }

    public function testHttpErrorBecomesExceptionForRegistryFallback(): void
    {
        $http = new MockHttpClient([new MockResponse('nope', ['http_code' => 500])]);
        $adapter = new TavilyAdapter(new TavilyClient($http, $this->plugKeys('tavily'), $this->plugConfig()));

        $this->expectException(\RuntimeException::class);
        $adapter->search(new WebSearchQuery('synaplan'));
    }

    private function searxngClient(): SearxngClient
    {
        return new SearxngClient(
            $this->mockClient('searxng/search.json'),
            $this->plugConfig(),
            'http://searxng.test',
        );
    }

    private function tavilyClient(): TavilyClient
    {
        return new TavilyClient($this->mockClient('tavily/search.json'), $this->plugKeys('tavily'), $this->plugConfig());
    }

    private function exaClient(): ExaClient
    {
        return new ExaClient($this->mockClient('exa/search.json'), $this->plugKeys('exa'), $this->plugConfig());
    }

    private function firecrawlClient(): FirecrawlClient
    {
        return new FirecrawlClient($this->mockClient('firecrawl/search.json'), $this->plugKeys('firecrawl'), $this->plugConfig());
    }

    private function specstreamClient(): SpecStreamClient
    {
        return new SpecStreamClient($this->mockClient('specstream/search.json'), $this->plugKeys('specstream'), $this->plugConfig());
    }

    private function perplexityClient(): PerplexitySearchClient
    {
        $keys = $this->createMock(ProviderKeyStore::class);
        $keys->method('getKey')->with('perplexity')->willReturn('test-key');

        return new PerplexitySearchClient($this->mockClient('perplexity/search.json'), $keys, $this->plugConfig());
    }

    private function youComClient(bool $withKey): YouComClient
    {
        $keys = $withKey ? $this->plugKeys('you') : $this->plugKeysEmpty();

        return new YouComClient($this->mockClient('you/search.json'), $keys, $this->plugConfig());
    }

    private function plugKeysEmpty(): PlugKeyStore
    {
        $keys = $this->createMock(PlugKeyStore::class);
        $keys->method('getKey')->willReturn(null);

        return $keys;
    }

    private function mockClient(string $relative): MockHttpClient
    {
        $path = dirname(__DIR__, 2).'/Fixtures/web_search/'.$relative;

        return new MockHttpClient([
            new MockResponse((string) file_get_contents($path), [
                'http_code' => 200,
                'response_headers' => ['content-type' => 'application/json'],
            ]),
        ]);
    }

    private function plugKeys(string $provider): PlugKeyStore
    {
        $keys = $this->createMock(PlugKeyStore::class);
        $keys->method('getKey')->with($provider)->willReturn('test-key');

        return $keys;
    }

    private function plugConfig(): PlugConfigService
    {
        return new PlugConfigService($this->emptyConfigRepo());
    }

    private function emptyConfigRepo(): ConfigRepository
    {
        $repo = $this->createMock(ConfigRepository::class);
        $repo->method('getValue')->willReturn(null);

        return $repo;
    }
}
