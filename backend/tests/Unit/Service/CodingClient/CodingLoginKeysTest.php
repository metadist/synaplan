<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CodingClient;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Exception\ApiKeyLimitReachedException;
use App\Exception\ApiKeyPlanRequiredException;
use App\Repository\ApiKeyRepository;
use App\Repository\UserRepository;
use App\Security\ApiKeyScope;
use App\Service\ApiKey\ManualApiKeyService;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\CodingClient\ClientNetwork;
use App\Service\CodingClient\CodingLogin;
use App\Service\CodingClient\CodingLoginKeys;
use App\Service\CodingClient\CodingLoginStatus;
use App\Tests\Support\ClockedRedis;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class CodingLoginKeysTest extends TestCase
{
    use ClockedRedis;

    private const CODE = '7K3MPQ9XWR2T';
    /** Ten minutes after the clock of the test. */
    private const EXPIRES_AT = 1798719000;

    private CodingLogin $login;
    private int $activeKeys = 0;
    private bool $billing = false;
    private bool $accountExists = true;
    private bool $storageFails = false;

    /** @var list<ApiKey> */
    private array $saved = [];

    public function testTheTerminalGetsOneKeyThatReachesTheModelsOnly(): void
    {
        $keys = $this->keys();
        self::assertSame(['status' => CodingLoginStatus::Waiting, 'key' => null], $keys->collect(self::CODE, self::EXPIRES_AT, self::here()));
        self::assertTrue($keys->approve(self::CODE, $this->user(), self::here(), true));
        self::assertSame([], $this->saved, 'no key before the terminal collects it');

        ['status' => $status, 'key' => $key] = $keys->collect(self::CODE, self::EXPIRES_AT, self::here());

        self::assertSame(CodingLoginStatus::Connected, $status);
        self::assertStringStartsWith('sk_', (string) $key);
        self::assertSame(
            [['Kilo Code / OpenCode, 2026-12-31 12:00', [ApiKeyScope::MODELS]]],
            array_map(static fn (ApiKey $saved): array => [$saved->getName(), $saved->getScopes()], $this->saved),
        );

        self::assertSame(['status' => CodingLoginStatus::Expired, 'key' => null], $keys->collect(self::CODE, self::EXPIRES_AT, self::here()));
        self::assertCount(1, $this->saved);
        self::assertSame(CodingLoginStatus::Connected, $this->login->status(self::CODE));
    }

    public function testAPlanWithoutApiKeysCannotAllowALogin(): void
    {
        $this->billing = true;
        $keys = $this->keys();
        $keys->collect(self::CODE, self::EXPIRES_AT, self::here());

        try {
            $keys->approve(self::CODE, $this->user(), self::here(), true);
            self::fail('The login was allowed.');
        } catch (ApiKeyPlanRequiredException) {
            self::assertSame(CodingLoginStatus::Waiting, $this->login->status(self::CODE), 'the person may pick a plan and come back');
        }
    }

    public function testAnAccountFullOfKeysCannotAllowALogin(): void
    {
        $this->activeKeys = ManualApiKeyService::MAX_ACTIVE_KEYS;
        $keys = $this->keys();
        $keys->collect(self::CODE, self::EXPIRES_AT, self::here());

        $this->expectException(ApiKeyLimitReachedException::class);
        $keys->approve(self::CODE, $this->user(), self::here(), true);
    }

    public function testTheLastKeyMayBeTakenBeforeTheTerminalCollects(): void
    {
        $keys = $this->keys();
        $keys->collect(self::CODE, self::EXPIRES_AT, self::here());
        $keys->approve(self::CODE, $this->user(), self::here(), true);
        $this->activeKeys = ManualApiKeyService::MAX_ACTIVE_KEYS;

        $this->assertEndsWithoutAKey($keys);
    }

    public function testAnAccountDeletedMeanwhileGetsNoKey(): void
    {
        $keys = $this->keys();
        $keys->collect(self::CODE, self::EXPIRES_AT, self::here());
        $keys->approve(self::CODE, $this->user(), self::here(), true);
        $this->accountExists = false;

        $this->assertEndsWithoutAKey($keys);
    }

    public function testAKeyThatCannotBeStoredDoesNotCountAsConnected(): void
    {
        $keys = $this->keys();
        $keys->collect(self::CODE, self::EXPIRES_AT, self::here());
        $keys->approve(self::CODE, $this->user(), self::here(), true);
        $this->storageFails = true;

        try {
            $keys->collect(self::CODE, self::EXPIRES_AT, self::here());
            self::fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            self::assertSame('no database', $e->getMessage());
        }

        $this->storageFails = false;
        $this->assertEndsWithoutAKey($keys);
    }

    /** The terminal is told to start over, and so is the person. */
    private function assertEndsWithoutAKey(CodingLoginKeys $keys): void
    {
        self::assertSame(['status' => CodingLoginStatus::Expired, 'key' => null], $keys->collect(self::CODE, self::EXPIRES_AT, self::here()));
        self::assertSame(CodingLoginStatus::Expired, $this->login->status(self::CODE));
        self::assertSame([], $this->saved);
    }

    private function keys(): CodingLoginKeys
    {
        $clock = new MockClock('2026-12-31 12:00:00');
        $this->login = new CodingLogin($this->clockedRedis($clock), $clock);

        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(fn (mixed $id): ?User => 42 === $id && $this->accountExists ? $this->user() : null);

        $apiKeys = $this->createStub(ApiKeyRepository::class);
        $apiKeys->method('countActiveByOwner')->willReturnCallback(fn (): int => $this->activeKeys);
        $apiKeys->method('save')->willReturnCallback(function (ApiKey $key): void {
            if ($this->storageFails) {
                throw new \RuntimeException('no database');
            }
            $this->saved[] = $key;
        });

        $billing = $this->createStub(BillingService::class);
        $billing->method('isEnabled')->willReturn($this->billing);

        return new CodingLoginKeys($this->login, $users, new ManualApiKeyService($apiKeys), new PremiumFeatureGate($billing), $clock, new NullLogger());
    }

    private static function here(): ClientNetwork
    {
        return ClientNetwork::of('203.0.113.7');
    }

    private function user(): User
    {
        $user = (new User())->setMail('coder@synaplan.internal')->setUserLevel('NEW')->setEmailVerified(true);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 42);

        return $user;
    }
}
