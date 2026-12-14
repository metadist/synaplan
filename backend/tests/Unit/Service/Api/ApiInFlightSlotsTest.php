<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Service\Api\ApiInFlightSlots;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

final class ApiInFlightSlotsTest extends TestCase
{
    public function testAnAccountGetsExactlyTheCapOfSlotsAndAFreedOneComesBack(): void
    {
        $slots = new ApiInFlightSlots(new LockFactory(new InMemoryStore()), new NullLogger());

        $held = [];
        for ($i = 0; $i < ApiInFlightSlots::MAX_CONCURRENT; ++$i) {
            $slot = $slots->acquire(7);
            self::assertInstanceOf(LockInterface::class, $slot);
            $held[] = $slot;
        }
        self::assertNull($slots->acquire(7), 'One request past the cap must find no slot.');
        $other = $slots->acquire(8);
        self::assertInstanceOf(LockInterface::class, $other, 'Another account has its own slots.');

        $held[1]->release();
        $held[1] = $slots->acquire(7);
        self::assertInstanceOf(LockInterface::class, $held[1], 'A finished request frees its slot.');
        self::assertNull($slots->acquire(7));
    }

    public function testAnUnreachableLockStoreLetsTheRequestRunWithoutASlot(): void
    {
        $store = new class implements PersistingStoreInterface {
            public function save(Key $key): void
            {
                throw new LockStorageException('down');
            }

            public function delete(Key $key): void
            {
            }

            public function exists(Key $key): bool
            {
                return false;
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
            }
        };

        self::assertTrue((new ApiInFlightSlots(new LockFactory($store), new NullLogger()))->acquire(7));
    }
}
