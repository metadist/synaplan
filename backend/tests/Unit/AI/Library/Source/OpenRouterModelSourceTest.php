<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Library\Source;

use App\AI\Library\ListedHost;
use App\AI\Library\ListedModel;
use App\AI\Library\ListingFetcher;
use App\AI\Library\Source\OpenRouterModelSource;
use App\Tests\Unit\AI\Library\LibraryTestKit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OpenRouterModelSourceTest extends TestCase
{
    use LibraryTestKit;

    private const MODELS = 'https://openrouter.ai/api/v1/models';
    private const ZDR = 'https://openrouter.ai/api/v1/endpoints/zdr';
    private const QWEN_ENDPOINTS = 'https://openrouter.ai/api/v1/models/qwen/qwen4-35b-a3b/endpoints';

    public function testListsPricedTextModelsAndLeavesOutRoutersAliasesAndImageOutput(): void
    {
        $listing = $this->source()->listing();

        $this->assertTrue($listing->ok);
        $this->assertNull($listing->error);
        $this->assertSame(
            ['meta/muse-ember-1.1:free', 'qwen/qwen4-35b-a3b', 'openai/gpt-6.2-astra-pro', 'inclusionai/ling-3.0-flash-vl', 'z-ai/glm-5.3'],
            array_map(static fn (ListedModel $model): string => $model->providerId, $listing->models),
            'openrouter/auto (price -1), ~recursive/flint-latest:free (alias) and google/gemini-nano-banana-3 (image output) stay out',
        );
        $this->assertSame([self::MODELS, self::ZDR], $this->requestedUrls());
    }

    public function testMapsOneModel(): void
    {
        $qwen = $this->source()->listing()->find('qwen/qwen4-35b-a3b');

        $this->assertNotNull($qwen);
        $this->assertSame('openrouter', $qwen->source);
        $this->assertSame('Qwen4 35B A3B', $qwen->name);
        $this->assertSame('alibaba', $qwen->lab);
        $this->assertSame('qwen/qwen4-35b-a3b', $qwen->groupKey);
        $this->assertSame(['chat', 'pic2text'], $qwen->capabilities->tasks);
        $this->assertSame(['tool_use', 'vision', 'reasoning', 'structured_output'], $qwen->capabilities->features);
        $this->assertSame(1048576, $qwen->capabilities->contextWindow);
        $this->assertSame(65536, $qwen->capabilities->maxOutput);
        $this->assertSame(['none', 'low', 'high', 'xhigh'], $qwen->capabilities->reasoningLevels);
        $this->assertSame('high', $qwen->capabilities->reasoningDefault);
        $this->assertSame(0.024, $qwen->prices->in);
        $this->assertSame(0.144, $qwen->prices->out);
        $this->assertSame(0.0012, $qwen->prices->cacheRead);
        $this->assertNull($qwen->prices->tier);
        $this->assertTrue($qwen->facts->openWeights);
        $this->assertTrue($qwen->facts->zeroRetention);
        $this->assertNull($qwen->facts->jurisdiction, 'the host varies');
        $this->assertSame('qwen/qwen4-35b-a3b-20261203', $qwen->facts->canonicalSlug);
        $this->assertNull($qwen->facts->expiresOn);
        $this->assertStringStartsWith('Qwen4-35B-A3B is an open-weight', (string) $qwen->description);
        $this->assertFalse($qwen->isFree());
    }

    public function testTheListingCarriesEachModelsZeroRetentionHosts(): void
    {
        $qwen = $this->source()->listing()->find('qwen/qwen4-35b-a3b');

        $this->assertNotNull($qwen);
        $this->assertSame(['io-net/fp8', 'makora/fp4'], array_map(static fn (ListedHost $host): string => $host->id, $qwen->hosts));
        $this->assertSame(['fp8', 'fp4'], array_map(static fn (ListedHost $host): ?string => $host->quantization, $qwen->hosts));
        $this->assertSame([0.06, 0.06], array_map(static fn (ListedHost $host): float => $host->prices->in, $qwen->hosts));
        $this->assertSame([true, true], array_map(static fn (ListedHost $host): ?bool => $host->zeroRetention, $qwen->hosts));
    }

    public function testReadsTheLongContextTierAndTheCacheWritePrice(): void
    {
        $model = $this->source()->listing()->find('openai/gpt-6.2-astra-pro');

        $this->assertNotNull($model);
        $this->assertSame(8.0, $model->prices->in);
        $this->assertSame(40.0, $model->prices->out);
        $this->assertSame(1.25, $model->prices->cacheWriteMultiplier, 'cache write $10 over input $8');
        $tier = $model->prices->tier;
        $this->assertNotNull($tier);
        $this->assertSame(272000, $tier->thresholdTokens);
        $this->assertSame(16.0, $tier->priceInAbove);
        $this->assertSame(60.0, $tier->priceOutAbove);
        $this->assertSame(0.8, $tier->cachePriceInAbove);
    }

    public function testGroupsAModelUnderItsHuggingFaceIdAndKeepsTheExpiryDate(): void
    {
        $listing = $this->source()->listing();

        $glm = $listing->find('z-ai/glm-5.3');
        $this->assertNotNull($glm);
        $this->assertSame('zai-org/glm-5.3', $glm->groupKey);
        $this->assertSame('zhipu', $glm->lab);
        $this->assertSame(['chat'], $glm->capabilities->tasks);

        $ling = $listing->find('inclusionai/ling-3.0-flash-vl');
        $this->assertNotNull($ling);
        $this->assertSame('2026-12-15', $ling->facts->expiresOn);
        $this->assertSame('inclusionai', $ling->lab, 'an unknown author is used as written');
    }

    public function testAFreeVariantIsListedAndMarkedFree(): void
    {
        $free = $this->source()->listing()->find('meta/muse-ember-1.1:free');

        $this->assertNotNull($free);
        $this->assertTrue($free->isFree());
        $this->assertSame('meta/muse-ember-1.1', $free->groupKey);
    }

    public function testAnEndpointWithSafetyRetentionKeepsPromptData(): void
    {
        $listing = $this->source()->listing();

        $free = $listing->find('meta/muse-ember-1.1:free');
        $this->assertNotNull($free);
        $this->assertFalse($free->facts->zeroRetention, 'its only endpoint on the list keeps prompts for abuse checks');
        $this->assertSame([], $free->hosts);

        $pro = $listing->find('openai/gpt-6.2-astra-pro');
        $this->assertNotNull($pro);
        $this->assertFalse($pro->facts->zeroRetention, 'both OpenAI endpoints have safety retention');
    }

    public function testRowsThatAreNotObjectsAreAFailedRead(): void
    {
        $listing = $this->source([self::MODELS => '{"data":[null,"unavailable"]}', self::ZDR => 'openrouter-zdr.json'])->listing();

        $this->assertFalse($listing->ok);
        $this->assertSame('openrouter.ai answered 2 rows and none could be read', $listing->error);
    }

    public function testRowsOfWhichNoneCanBeReadAreAFailedRead(): void
    {
        $listing = $this->source([self::MODELS => '{"data":[{"id":"~moving/alias"}]}', self::ZDR => 'openrouter-zdr.json'])->listing();

        $this->assertFalse($listing->ok);
        $this->assertSame('openrouter.ai answered 1 row and none could be read', $listing->error);
    }

    public function testAZeroRetentionListOfWhichNoneCanBeReadIsAFailedRead(): void
    {
        $listing = $this->source([self::MODELS => 'openrouter-models.json', self::ZDR => '{"data":[{"unexpected_format":true}]}'])->listing();

        $this->assertFalse($listing->ok, 'otherwise every model would lose its zero retention for an hour');
        $this->assertSame('openrouter.ai (zero-retention list) answered 1 row and none could be read', $listing->error);
    }

    /**
     * The decoded body cannot tell `{"data":{}}` from `{"data":[]}`, and no
     * consolidator lists nothing: an empty answer must not replace the last
     * good listing.
     */
    public function testAnEmptyListIsAFailedRead(): void
    {
        foreach (['{"data":[]}', '{"data":{}}'] as $body) {
            $listing = $this->source([self::MODELS => $body, self::ZDR => 'openrouter-zdr.json'])->listing();

            $this->assertFalse($listing->ok, $body);
            $this->assertSame('openrouter.ai answered an empty list', $listing->error, $body);
        }
    }

    public function testTheListsAreReadWithoutAKeyAndOncePerHour(): void
    {
        $source = $this->source();
        $source->listing();
        $source->listing();

        $this->assertCount(2, $this->requests, 'the second read is served from the cache');
        foreach ($this->requests as $request) {
            $this->assertSame('GET', $request['method']);
            $this->assertEquals(30, $request['max_duration'], 'a trickling answer must not hold the cache lock');
            $this->assertSame([], array_values(array_filter($request['headers'], static fn (string $header): bool => str_starts_with(strtolower($header), 'authorization'))));
        }
    }

    public function testAFailedReadIsNotAnEmptyList(): void
    {
        $listing = $this->source([self::MODELS => 503, self::ZDR => 'openrouter-zdr.json'])->listing();

        $this->assertFalse($listing->ok);
        $this->assertSame([], $listing->models);
        $this->assertNull($listing->fetchedAt);
        $this->assertSame('openrouter.ai answered HTTP 503', $listing->error);
    }

    public function testListsEveryHostOfOneModelAndMarksTheZeroRetentionOnes(): void
    {
        $hosts = $this->source()->hosts('qwen/qwen4-35b-a3b');

        $this->assertNotNull($hosts);
        $this->assertSame(
            ['darkbloom/int4' => false, 'chutes/fp4' => false, 'io-net/fp8' => true, 'makora/fp4' => true],
            array_combine(array_map(static fn (ListedHost $host): string => $host->id, $hosts), array_map(static fn (ListedHost $host): ?bool => $host->zeroRetention, $hosts)),
        );
        $this->assertSame('Darkbloom', $hosts[0]->name);
        $this->assertSame('int4', $hosts[0]->quantization);
        $this->assertSame(0.024, $hosts[0]->prices->in);
        $this->assertSame(0.144, $hosts[0]->prices->out);
        $this->assertSame(100.0, $hosts[0]->uptimeDay);
        $this->assertTrue($hosts[0]->live);
        $this->assertSame(['tool_use', 'structured_output'], $hosts[0]->features);
        $this->assertSame(262144, $hosts[2]->contextWindow);
    }

    public function testHostsOfAnIdOutsideTheSlugPatternAreNotRequested(): void
    {
        $source = $this->source();

        $this->assertNull($source->hosts('../key'));
        $this->assertNull($source->hosts('qwen/qwen4?x=1'));
        $this->assertSame([], $this->requests);
    }

    public function testHostsWithoutAnEndpointListAreUnknownAndAskedForAgain(): void
    {
        $source = $this->source([self::MODELS => 'openrouter-models.json', self::ZDR => 'openrouter-zdr.json', self::QWEN_ENDPOINTS => '{"data":{"id":"qwen/qwen4-35b-a3b"}}']);

        $this->assertNull($source->hosts('qwen/qwen4-35b-a3b'));
        $this->assertNull($source->hosts('qwen/qwen4-35b-a3b'));
        $this->assertCount(2, array_filter($this->requestedUrls(), static fn (string $url): bool => self::QWEN_ENDPOINTS === $url), 'a failed read is not kept');
    }

    public function testHostsOfWhichNoneCanBeReadAreUnknownAndAskedForAgain(): void
    {
        $source = $this->source([self::MODELS => 'openrouter-models.json', self::ZDR => 'openrouter-zdr.json', self::QWEN_ENDPOINTS => '{"data":{"endpoints":[{}]}}']);

        $this->assertNull($source->hosts('qwen/qwen4-35b-a3b'));
        $this->assertNull($source->hosts('qwen/qwen4-35b-a3b'));
        $this->assertCount(2, array_filter($this->requestedUrls(), static fn (string $url): bool => self::QWEN_ENDPOINTS === $url));
    }

    public function testHostZeroRetentionFollowsTheCurrentListing(): void
    {
        $zdr = json_decode(self::fixture('openrouter-zdr.json'), true, flags: JSON_THROW_ON_ERROR);
        $withoutIoNet = json_encode(['data' => array_values(array_filter($zdr['data'], static fn (array $endpoint): bool => 'io-net/fp8' !== $endpoint['tag']))], JSON_THROW_ON_ERROR);
        $zdrReads = 0;
        $fetcher = new ListingFetcher(new MockHttpClient(static function (string $method, string $url) use (&$zdrReads, $withoutIoNet): MockResponse {
            return match ($url) {
                self::MODELS => new MockResponse(self::fixture('openrouter-models.json')),
                self::ZDR => 1 === ++$zdrReads ? new MockResponse(self::fixture('openrouter-zdr.json')) : new MockResponse($withoutIoNet),
                self::QWEN_ENDPOINTS => new MockResponse(self::fixture('openrouter-endpoints-qwen4.json')),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }));
        $cache = $this->listingCache();
        $source = new OpenRouterModelSource($fetcher, $cache, $this->connection());
        $ioNet = static fn (array $hosts): ?bool => array_values(array_filter($hosts, static fn (ListedHost $host): bool => 'io-net/fp8' === $host->id))[0]->zeroRetention ?? null;

        $this->assertTrue($ioNet($source->hosts('qwen/qwen4-35b-a3b') ?? []));
        $cache->forget(OpenRouterModelSource::ID);

        $this->assertFalse($ioNet($source->hosts('qwen/qwen4-35b-a3b') ?? []), 'the hosts come from the cache, their zero retention from the new listing');
        $this->assertSame(2, $zdrReads);
    }

    public function testHostZeroRetentionIsUnknownWhenTheListingCannotBeRead(): void
    {
        $hosts = $this->source([self::MODELS => 503, self::QWEN_ENDPOINTS => 'openrouter-endpoints-qwen4.json'])->hosts('qwen/qwen4-35b-a3b');

        $this->assertNotNull($hosts);
        $this->assertCount(4, $hosts);
        $this->assertSame([null, null, null, null], array_map(static fn (ListedHost $host): ?bool => $host->zeroRetention, $hosts));
    }

    public function testIsUsableOnlyWithAKey(): void
    {
        $this->assertFalse((new OpenRouterModelSource($this->fetcher([]), $this->listingCache(), $this->connection(false)))->isUsable());
    }

    /**
     * @param array<string, string|int>|null $answers
     */
    private function source(?array $answers = null): OpenRouterModelSource
    {
        return new OpenRouterModelSource(
            $this->fetcher($answers ?? [
                self::MODELS => 'openrouter-models.json',
                self::ZDR => 'openrouter-zdr.json',
                self::QWEN_ENDPOINTS => 'openrouter-endpoints-qwen4.json',
            ]),
            $this->listingCache(),
            $this->connection(),
        );
    }
}
