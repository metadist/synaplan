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
    private const IP = '203.0.113.7';

    private CodingLogin $login;
    private int $activeKeys = 0;
    private bool $billing = false;
    private bool $accountExists = true;

    /** @var list<ApiKey> */
    private array $saved = [];

    public function testTheTerminalGetsOneKeyThatReachesTheModelsOnly(): void
    {
        $keys = $this->keys();
        self::assertSame(['status' => CodingLoginStatus::Waiting, 'key' => null], $keys->collect(self::CODE, self::IP));
        self::assertTrue($keys->approve(self::CODE, $this->user()));
        self::assertSame([], $this->saved, 'no key before the terminal collects it');

        ['status' => $status, 'key' => $key] = $keys->collect(self::CODE, self::IP);

        self::assertSame(CodingLoginStatus::Connected, $status);
        self::assertStringStartsWith('sk_', (string) $key);
        self::assertSame(
            [['Kilo Code / OpenCode, 2026-12-31 12:00', [ApiKeyScope::API]]],
            array_map(static fn (ApiKey $saved): array => [$saved->getName(), $saved->getScopes()], $this->saved),
        );

        self::assertSame(['status' => CodingLoginStatus::Expired, 'key' => null], $keys->collect(self::CODE, self::IP));
        self::assertCount(1, $this->saved);
    }

    public function testAPlanWithoutApiKeysCannotAllowALogin(): void
    {
        $this->billing = true;
        $keys = $this->keys();
        $keys->collect(self::CODE, self::IP);

        try {
            $keys->approve(self::CODE, $this->user());
            self::fail('The login was allowed.');
        } catch (ApiKeyPlanRequiredException) {
            self::assertSame(CodingLoginStatus::Waiting, $this->login->status(self::CODE), 'the person may pick a plan and come back');
        }
    }

    public function testAnAccountFullOfKeysCannotAllowALogin(): void
    {
        $this->activeKeys = ManualApiKeyService::MAX_ACTIVE_KEYS;
        $keys = $this->keys();
        $keys->collect(self::CODE, self::IP);

        $this->expectException(ApiKeyLimitReachedException::class);
        $keys->approve(self::CODE, $this->user());
    }

    public function testTheLastKeyMayBeTakenBeforeTheTerminalCollects(): void
    {
        $keys = $this->keys();
        $keys->collect(self::CODE, self::IP);
        $keys->approve(self::CODE, $this->user());
        $this->activeKeys = ManualApiKeyService::MAX_ACTIVE_KEYS;

        self::assertSame(['status' => CodingLoginStatus::Denied, 'key' => null], $keys->collect(self::CODE, self::IP));
        self::assertSame([], $this->saved);
    }

    public function testAnAccountDeletedMeanwhileGetsNoKey(): void
    {
        $keys = $this->keys();
        $keys->collect(self::CODE, self::IP);
        $keys->approve(self::CODE, $this->user());
        $this->accountExists = false;

        self::assertSame(['status' => CodingLoginStatus::Denied, 'key' => null], $keys->collect(self::CODE, self::IP));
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
            $this->saved[] = $key;
        });

        $billing = $this->createStub(BillingService::class);
        $billing->method('isEnabled')->willReturn($this->billing);

        return new CodingLoginKeys($this->login, $users, new ManualApiKeyService($apiKeys), new PremiumFeatureGate($billing), $clock, new NullLogger());
    }

    private function user(): User
    {
        $user = (new User())->setMail('coder@synaplan.internal')->setUserLevel('NEW')->setEmailVerified(true);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 42);

        return $user;
    }
}
