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
        /** @var \ArrayObject<string, array{string|list<string>, ?int}> $store */
        $store = new \ArrayObject();
        $now = static fn (): int => $clock->now()->getTimestamp();
        $held = static fn (string $key): string|array|null => isset($store[$key]) && (null === $store[$key][1] || $store[$key][1] > $now()) ? $store[$key][0] : null;
        $get = static fn (string $key): ?string => \is_string($held($key)) ? $held($key) : null;
        $members = static fn (string $key): array => \is_array($held($key)) ? $held($key) : [];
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
        $redis->method('increment')->willReturnCallback(static function (string $key, int $by = 1) use ($get, $store): int {
            $before = $get($key);
            $next = (int) $before + $by;
            $store[$key] = [(string) $next, null === $before ? null : $store[$key][1]];

            return $next;
        });
        // The one script these classes run: one off each count, or off none.
        $redis->method('eval')->willReturnCallback(static function (string $script, array $keys) use ($get, $store): int {
            TestCase::assertStringContainsString("redis.call('DECR', key)", $script);
            foreach ($keys as $key) {
                if ((int) $get($key) < 1) {
                    return 0;
                }
            }
            foreach ($keys as $key) {
                $store[$key] = [(string) ((int) $get($key) - 1), $store[$key][1]];
            }

            return 1;
        });
        $redis->method('expire')->willReturnCallback(static function (string $key, int $ttl) use ($store, $now): bool {
            $store[$key] = [$store[$key][0], $now() + $ttl];

            return true;
        });

        $redis->method('sAdd')->willReturnCallback(static function (string $key, string $member) use ($members, $store): bool {
            $before = $members($key);
            $store[$key] = [array_values(array_unique([...$before, $member])), [] === $before ? null : $store[$key][1]];

            return true;
        });
        $redis->method('sMembers')->willReturnCallback($members);

        return $redis;
    }
}
