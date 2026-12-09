<?php

declare(strict_types=1);

namespace App\Service\SmartSearch\Index;

use App\Message\SearchReindexUserMessage;
use App\Repository\ConfigRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * First full index build of a user. Rows in BSEARCHINDEX do not prove it
 * ran: the index listener writes a row as soon as someone edits anything, so
 * a person active since the upgrade to Smart Search would keep a partial
 * index for good. A finished build is therefore recorded per user in BCONFIG
 * (owner = user, group `SMART_SEARCH`, setting `INDEX_BUILT`, value
 * {@see self::BUILD_VERSION}). A user without that row, which is everyone on
 * an install upgraded to this check, gets one build queued by their next
 * search, or by the search of someone they shared items with; the build is
 * idempotent, so a complete index only gets refreshed.
 *
 * The cache spares the database read and reports "indexing" while the
 * queued build runs; the handler marks it done or failed, so "indexing" never
 * outlives the actual run.
 */
final readonly class BackfillTracker
{
    public const CONFIG_GROUP = 'SMART_SEARCH';
    public const CONFIG_SETTING = 'INDEX_BUILT';

    /** Bump to build every user's index once more, e.g. when a source kind is added. */
    public const BUILD_VERSION = '1';

    /** Carries the version, so a bump also drops the cached "done" states. */
    private const KEY_PREFIX = 'smart_search.build.v'.self::BUILD_VERSION.'.';
    private const STATE_PENDING = 'pending';
    private const STATE_FAILED = 'failed';
    private const STATE_DONE = 'done';
    private const PENDING_TTL = 3600;
    private const RETRY_TTL = 900;
    private const DONE_TTL = 86400;

    public function __construct(
        private ConfigRepository $configs,
        private MessageBusInterface $bus,
        private CacheInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool true while the first build is still pending
     */
    public function ensure(int $userId): bool
    {
        try {
            $state = $this->cache->get(self::KEY_PREFIX.$userId, function (ItemInterface $item) use ($userId): string {
                if ($this->isBuilt($userId)) {
                    $item->expiresAfter(self::DONE_TTL);

                    return self::STATE_DONE;
                }
                $this->bus->dispatch(new SearchReindexUserMessage($userId));
                $item->expiresAfter(self::PENDING_TTL);

                return self::STATE_PENDING;
            });

            return self::STATE_PENDING === $state;
        } catch (\Throwable $e) {
            $this->logger->warning('Smart Search backfill check failed', ['user_id' => $userId, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Records a finished full build of this user's index. */
    public function markDone(int $userId): void
    {
        $this->configs->upsertValue($userId, self::CONFIG_GROUP, self::CONFIG_SETTING, self::BUILD_VERSION);
        $this->store($userId, self::STATE_DONE, self::DONE_TTL);
    }

    /**
     * A failed build is queued again by the first search after
     * {@see self::RETRY_TTL}, not by every search, so a build that keeps
     * failing cannot flood the index queue.
     */
    public function markFailed(int $userId): void
    {
        $this->store($userId, self::STATE_FAILED, self::RETRY_TTL);
    }

    private function store(int $userId, string $state, int $ttl): void
    {
        $key = self::KEY_PREFIX.$userId;
        $this->cache->delete($key);
        $this->cache->get($key, static function (ItemInterface $item) use ($state, $ttl): string {
            $item->expiresAfter($ttl);

            return $state;
        });
    }

    private function isBuilt(int $userId): bool
    {
        return self::BUILD_VERSION === ($this->configs->ownValues($userId, self::CONFIG_GROUP)[self::CONFIG_SETTING] ?? null);
    }
}
