<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Auth\OidcFirstSignInLock;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** The first sign-in lock of a test, held in its own memory. */
final class FirstSignInLockFixture
{
    public static function inMemory(): OidcFirstSignInLock
    {
        return new OidcFirstSignInLock(new LockFactory(new InMemoryStore()), new NullLogger(), new MockClock());
    }
}
