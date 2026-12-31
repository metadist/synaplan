<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Infrastructure\RedisService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;

/**
 * @phpstan-require-extends TestCase
 */
trait ClockedRedis
{
    /** Redis in memory, with keys that lapse by the test's clock. */
    private function clockedRedis(ClockInterface $clock): RedisService
    {
        /** @var \ArrayObject<string, array{string, ?int}> $store */
        $store = new \ArrayObject();
        $now = static fn (): int => $clock->now()->getTimestamp();
        $get = static fn (string $key): ?string => isset($store[$key]) && (null === $store[$key][1] || $store[$key][1] > $now()) ? $store[$key][0] : null;
        $set = static function (string $key, string $value, ?int $ttl = null) use ($store, $now): bool {
            $store[$key] = [$value, null === $ttl ? null : $now() + $ttl];

            return true;
        };
        $redis = $this->createStub(RedisService::class);
        $redis->method('get')->willReturnCallback($get);
        $redis->method('set')->willReturnCallback($set);
        $redis->method('exists')->willReturnCallback(static fn (string $key): bool => null !== $get($key));
        $redis->method('setIfAbsent')->willReturnCallback(static fn (string $key, string $value, int $ttl): bool => null === $get($key) && $set($key, $value, $ttl));
        $redis->method('getAndDelete')->willReturnCallback(static function (string $key) use ($get, $store): ?string {
            $value = $get($key);
            unset($store[$key]);

            return $value;
        });
        $redis->method('delete')->willReturnCallback(static function (string $key) use ($store): bool {
            unset($store[$key]);

            return true;
        });
        $redis->method('increment')->willReturnCallback(static function (string $key) use ($get, $store): int {
            $next = (int) $get($key) + 1;
            $store[$key] = [(string) $next, 1 === $next ? null : $store[$key][1]];

            return $next;
        });
        $redis->method('expire')->willReturnCallback(static function (string $key, int $ttl) use ($store, $now): bool {
            $store[$key] = [$store[$key][0], $now() + $ttl];

            return true;
        });

        return $redis;
    }
}
