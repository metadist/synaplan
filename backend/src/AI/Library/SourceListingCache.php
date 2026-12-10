<?php

declare(strict_types=1);

namespace App\AI\Library;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The shared cache in front of every source (02 §2.3).
 *
 * A listing is kept for an hour. A cold entry is filled under the cache's
 * lock, so people opening the Library at once cost the source one call on
 * each node. A good listing is also kept for 24 hours as the last good one:
 * when a read fails, that listing is served with `ok = false` and its own
 * age, and the read is tried again after five minutes.
 */
final readonly class SourceListingCache
{
    public const TTL_SECONDS = 3600;
    public const LAST_GOOD_SECONDS = 86400;
    public const RETRY_SECONDS = 300;

    private const KEY_PREFIX = 'model_library.listing.';
    private const LAST_GOOD_PREFIX = 'model_library.last_good.';
    private const HOSTS_PREFIX = 'model_library.hosts.';

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheInterface&CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param \Closure(): list<ListedModel> $read throws {@see ModelSourceUnavailableException}
     */
    public function listing(string $sourceId, \Closure $read): SourceListing
    {
        return $this->cache->get(self::KEY_PREFIX.$sourceId, function (ItemInterface $item) use ($sourceId, $read): SourceListing {
            try {
                $fresh = SourceListing::read($read(), $this->clock->now());
            } catch (ModelSourceUnavailableException $e) {
                $this->logger->warning('Model source could not be read', ['source' => $sourceId, 'error' => $e->getMessage()]);
                $lastGood = $this->lastGood($sourceId);
                // Kept five minutes, but never past the last good listing's 24 hours.
                $item->expiresAfter(null === $lastGood ? self::RETRY_SECONDS : min(self::RETRY_SECONDS, $this->secondsLeft($lastGood)));

                return SourceListing::failed($e->getMessage(), $lastGood);
            }

            $item->expiresAfter(self::TTL_SECONDS);
            $lastGood = $this->cache->getItem(self::LAST_GOOD_PREFIX.$sourceId);
            $lastGood->set($fresh);
            $lastGood->expiresAfter(self::LAST_GOOD_SECONDS);
            $this->cache->save($lastGood);

            return $fresh;
        });
    }

    /**
     * One model's hosts, kept for an hour. A failed read is not kept.
     *
     * @param \Closure(): list<ListedHost> $read throws {@see ModelSourceUnavailableException}
     *
     * @return list<ListedHost>|null
     */
    public function hosts(string $sourceId, string $providerId, \Closure $read): ?array
    {
        return $this->cache->get(self::HOSTS_PREFIX.$sourceId.'.'.hash('xxh128', $providerId), function (ItemInterface $item, bool &$save) use ($sourceId, $read): ?array {
            try {
                $item->expiresAfter(self::TTL_SECONDS);

                return $read();
            } catch (ModelSourceUnavailableException $e) {
                $this->logger->warning('Model hosts could not be read', ['source' => $sourceId, 'error' => $e->getMessage()]);
                $save = false;

                return null;
            }
        });
    }

    /** Drop a source's cached listing, so the next read goes to the source. */
    public function forget(string $sourceId): void
    {
        $this->cache->delete(self::KEY_PREFIX.$sourceId);
    }

    /** How long a last good listing may still be served; at least one second. */
    private function secondsLeft(SourceListing $lastGood): int
    {
        $age = $this->clock->now()->getTimestamp() - (int) $lastGood->fetchedAt?->getTimestamp();

        return max(1, self::LAST_GOOD_SECONDS - $age);
    }

    private function lastGood(string $sourceId): ?SourceListing
    {
        $item = $this->cache->getItem(self::LAST_GOOD_PREFIX.$sourceId);
        $lastGood = $item->isHit() ? $item->get() : null;
        if (!$lastGood instanceof SourceListing || null === $lastGood->fetchedAt) {
            return null;
        }

        $age = $this->clock->now()->getTimestamp() - $lastGood->fetchedAt->getTimestamp();

        return $age < self::LAST_GOOD_SECONDS ? $lastGood : null;
    }
}
