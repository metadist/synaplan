<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Service\Auth\OidcFirstSignInLock;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

final class OidcFirstSignInLockTest extends TestCase
{
    private const ISSUER = 'oidc:https://idp.example';

    public function testTheSubjectIsHeldWhileItsSignInRunsAndFreeAfterwards(): void
    {
        $store = $this->recordingStore();
        $lock = new OidcFirstSignInLock(new LockFactory($store), new NullLogger());

        $answer = $lock->run(self::ISSUER, 'sub-a', static function () use ($store): string {
            self::assertCount(1, $store->held, 'Held while the account is made.');

            return 'signed in';
        });

        self::assertSame('signed in', $answer);
        self::assertSame([], $store->held);
    }

    public function testASignInThatFailsGivesTheSubjectBack(): void
    {
        $store = $this->recordingStore();
        $lock = new OidcFirstSignInLock(new LockFactory($store), new NullLogger());

        try {
            $lock->run(self::ISSUER, 'sub-a', self::failingSignIn(...));
            self::fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            self::assertSame('The account could not be written.', $e->getMessage());
        }

        self::assertSame([], $store->held);
    }

    public function testASubjectThatIsHeldElsewhereIsWaitedFor(): void
    {
        $store = $this->createMock(PersistingStoreInterface::class);
        $refusals = 1;
        $store->expects(self::exactly(2))->method('save')->willReturnCallback(static function () use (&$refusals): void {
            if ($refusals-- > 0) {
                throw new LockConflictedException();
            }
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $lock = new OidcFirstSignInLock(new LockFactory($store), $logger);

        self::assertSame('signed in', $lock->run(self::ISSUER, 'sub-a', static fn (): string => 'signed in'));
    }

    public function testAnotherSubjectOrIssuerDoesNotWait(): void
    {
        $lock = new OidcFirstSignInLock(new LockFactory(new InMemoryStore()), new NullLogger());

        $answer = $lock->run(self::ISSUER, 'sub-a', static fn () => $lock->run(
            self::ISSUER,
            'sub-b',
            static fn () => $lock->run('oidc:https://other.example', 'sub-a', static fn (): string => 'all three'),
        ));

        self::assertSame('all three', $answer);
    }

    public function testWithoutALockStoreTheSignInStillRuns(): void
    {
        $store = $this->createStub(PersistingStoreInterface::class);
        $store->method('save')->willThrowException(new \RuntimeException('The lock store is down.'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('OIDC first sign-in runs without its lock');

        $lock = new OidcFirstSignInLock(new LockFactory($store), $logger);

        self::assertSame('signed in', $lock->run(self::ISSUER, 'sub-a', static fn (): string => 'signed in'));
    }

    public function testALockThatCannotBeGivenBackDoesNotUndoTheSignIn(): void
    {
        $store = $this->createStub(PersistingStoreInterface::class);
        $store->method('delete')->willThrowException(new \RuntimeException('The lock store is down.'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('The lock of an OIDC first sign-in was not given back');

        $lock = new OidcFirstSignInLock(new LockFactory($store), $logger);

        self::assertSame('signed in', $lock->run(self::ISSUER, 'sub-a', static fn (): string => 'signed in'));
    }

    private static function failingSignIn(): string
    {
        throw new \RuntimeException('The account could not be written.');
    }

    /**
     * @return PersistingStoreInterface&object{held: array<string, true>}
     */
    private function recordingStore(): PersistingStoreInterface
    {
        return new class implements PersistingStoreInterface {
            /** @var array<string, true> */
            public array $held = [];

            public function save(Key $key): void
            {
                if (isset($this->held[(string) $key])) {
                    throw new LockConflictedException();
                }
                $this->held[(string) $key] = true;
            }

            public function delete(Key $key): void
            {
                unset($this->held[(string) $key]);
            }

            public function exists(Key $key): bool
            {
                return isset($this->held[(string) $key]);
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
            }
        };
    }
}
