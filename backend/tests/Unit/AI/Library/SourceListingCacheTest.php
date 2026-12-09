<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Library;

use App\AI\Library\ListedCapabilities;
use App\AI\Library\ListedFacts;
use App\AI\Library\ListedHost;
use App\AI\Library\ListedModel;
use App\AI\Library\ListedPrices;
use App\AI\Library\ModelSourceUnavailableException;
use App\AI\Library\SourceListingCache;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class SourceListingCacheTest extends TestCase
{
    private ArrayAdapter $pool;
    private MockClock $clock;
    private SourceListingCache $cache;

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->clock = new MockClock('2026-12-09 12:00:00');
        $this->cache = new SourceListingCache($this->pool, $this->clock, new NullLogger());
    }

    public function testAGoodReadIsKeptAndStamped(): void
    {
        $reads = 0;
        $read = static function () use (&$reads): array {
            ++$reads;

            return [self::model('a/one')];
        };

        $first = $this->cache->listing('src', $read);
        $second = $this->cache->listing('src', $read);

        $this->assertTrue($first->ok);
        $this->assertSame('2026-12-09 12:00:00', $first->fetchedAt?->format('Y-m-d H:i:s'));
        $this->assertEquals($first, $second);
        $this->assertSame(1, $reads);
    }

    public function testAFailedReadServesTheLastGoodListingWithItsAge(): void
    {
        $this->cache->listing('src', static fn (): array => [self::model('a/one')]);
        $this->cache->forget('src');
        $this->clock->sleep(7200);

        $listing = $this->cache->listing('src', static fn (): array => throw new ModelSourceUnavailableException('src answered HTTP 503'));

        $this->assertFalse($listing->ok);
        $this->assertSame('src answered HTTP 503', $listing->error);
        $this->assertSame(['a/one'], array_map(static fn (ListedModel $model): string => $model->providerId, $listing->models));
        $this->assertSame('2026-12-09 12:00:00', $listing->fetchedAt?->format('Y-m-d H:i:s'), 'the age of the last good read, not of the failure');
    }

    public function testALastGoodListingOlderThanADayIsNotServed(): void
    {
        $this->cache->listing('src', static fn (): array => [self::model('a/one')]);
        $this->cache->forget('src');
        $this->clock->sleep(SourceListingCache::LAST_GOOD_SECONDS + 60);

        $listing = $this->cache->listing('src', static fn (): array => throw new ModelSourceUnavailableException('down'));

        $this->assertFalse($listing->ok);
        $this->assertSame([], $listing->models);
        $this->assertNull($listing->fetchedAt);
    }

    public function testAFailedReadIsNotKeptPastTheLastGoodListingsDay(): void
    {
        $this->cache->listing('src', static fn (): array => [self::model('a/one')]);
        $this->cache->forget('src');
        $this->clock->sleep(SourceListingCache::LAST_GOOD_SECONDS - 60);

        $listing = $this->cache->listing('src', static fn (): array => throw new ModelSourceUnavailableException('down'));

        $this->assertSame(['a/one'], array_map(static fn (ListedModel $model): string => $model->providerId, $listing->models));
        $expiries = (fn (): array => $this->expiries)->call($this->pool);
        $this->assertLessThanOrEqual(microtime(true) + 61, $expiries['model_library.listing.src'] ?? INF, 'kept 60 seconds, not five minutes');
    }

    public function testEachSourceHasItsOwnEntry(): void
    {
        $this->cache->listing('one', static fn (): array => [self::model('a/one')]);
        $two = $this->cache->listing('two', static fn (): array => [self::model('b/two')]);

        $this->assertSame('b/two', $two->models[0]->providerId);
    }

    public function testHostsAreKeptButAFailedReadIsNot(): void
    {
        $reads = 0;
        $host = new ListedHost('h', 'Host', new ListedPrices(1.0, 2.0), null, null, null, null, true, null);

        $this->assertNull($this->cache->hosts('src', 'a/one', static function () use (&$reads): array {
            ++$reads;

            throw new ModelSourceUnavailableException('down');
        }));
        $this->assertSame([$host], $this->cache->hosts('src', 'a/one', static function () use (&$reads, $host): array {
            ++$reads;

            return [$host];
        }));
        $this->assertEquals([$host], $this->cache->hosts('src', 'a/one', static fn (): array => []));
        $this->assertSame(2, $reads);
    }

    private static function model(string $id): ListedModel
    {
        return new ListedModel('src', $id, $id, 'lab', $id, new ListedCapabilities(['chat'], []), new ListedPrices(1.0, 2.0), new ListedFacts());
    }
}
