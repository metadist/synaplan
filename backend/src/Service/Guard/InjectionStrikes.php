<?php

declare(strict_types=1);

namespace App\Service\Guard;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * How often one sender was held back in the last 24 hours, and which reply
 * they got last. The sender is stored only as a hash.
 *
 * A broken cache counts every hit as the first one: the sender gets a normal
 * reply instead of an error.
 */
final readonly class InjectionStrikes
{
    private const TTL_SECONDS = 86400;

    public function __construct(
        private CacheItemPoolInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Counts one more hit and returns the new count with the last variant.
     */
    public function record(GuardChannel $channel, string $sender): StrikeState
    {
        try {
            $item = $this->cache->getItem(self::key($channel, $sender));
            $stored = $item->isHit() ? $item->get() : null;
            $count = is_array($stored) && is_int($stored['count'] ?? null) ? $stored['count'] : 0;
            $last = is_array($stored) && is_int($stored['last'] ?? null) ? $stored['last'] : null;
            $state = new StrikeState($count + 1, $last);
            $item->set(['count' => $state->count, 'last' => $last]);
            $item->expiresAfter(self::TTL_SECONDS);
            $this->cache->save($item);

            return $state;
        } catch (\Throwable $e) {
            $this->logger->warning('Injection strike counter unavailable', ['error_class' => $e::class]);

            return new StrikeState(1, null);
        }
    }

    public function rememberVariant(GuardChannel $channel, string $sender, StrikeState $state, int $variant): void
    {
        try {
            $item = $this->cache->getItem(self::key($channel, $sender));
            $item->set(['count' => $state->count, 'last' => $variant]);
            $item->expiresAfter(self::TTL_SECONDS);
            $this->cache->save($item);
        } catch (\Throwable $e) {
            $this->logger->warning('Injection strike counter unavailable', ['error_class' => $e::class]);
        }
    }

    private static function key(GuardChannel $channel, string $sender): string
    {
        return 'guard_strikes_'.hash('sha256', $channel->value.':'.mb_strtolower(trim($sender)));
    }
}
