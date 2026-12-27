<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\User;
use App\Model\AccountOrigin;
use App\Security\AccountAccess;
use App\Security\AccountStatusChecker;
use App\Security\LocalTestAccountGate;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\PartnerAccountGate;
use App\Tests\Support\OidcProvidersFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

/**
 * The account states and what each may do (admission sign-up, AS1):
 * active uses the platform, pending_payment may only sign in (to pay),
 * suspended and banned may not sign in at all.
 */
final class AccountStatusCheckerTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: bool, 2: bool}>
     */
    public static function statusProvider(): iterable
    {
        //                                   status                                 isActive canSignIn
        yield 'active' => [User::ACCOUNT_STATUS_ACTIVE, true, true];
        yield 'pending payment' => [User::ACCOUNT_STATUS_PENDING_PAYMENT, false, true];
        yield 'suspended' => [User::ACCOUNT_STATUS_SUSPENDED, false, false];
        yield 'banned' => [User::ACCOUNT_STATUS_BANNED, false, false];
    }

    #[DataProvider('statusProvider')]
    public function testEachStatusHasExactlyOneMeaning(string $status, bool $isActive, bool $canSignIn): void
    {
        $user = (new User())->setAccountStatus($status);

        self::assertSame($isActive, $user->isActive());
        self::assertSame($canSignIn, $user->canSignIn());
        self::assertSame(User::ACCOUNT_STATUS_PENDING_PAYMENT === $status, $user->isPendingPayment());
    }

    #[DataProvider('statusProvider')]
    public function testTheCheckerLetsExactlyTheSignInStatesThrough(string $status, bool $isActive, bool $canSignIn): void
    {
        $user = (new User())->setAccountStatus($status);
        $checker = new AccountStatusChecker(new PartnerAccountGate(OidcProvidersFixture::none()), new LocalTestAccountGate('prod'));

        if (!$canSignIn) {
            $this->expectException(CustomUserMessageAccountStatusException::class);
        }
        $checker->checkPreAuth($user);
        if ($canSignIn) {
            $this->addToAssertionCount(1);
        }
    }

    public function testADefaultUserIsActive(): void
    {
        self::assertTrue((new User())->isActive());
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function partnerAccounts(): iterable
    {
        yield 'not a partner account' => [null, true];
        yield 'partner on' => ['acme', true];
        yield 'partner off' => ['quiet', false];
        yield 'partner unknown' => ['gone', false];
    }

    #[DataProvider('partnerAccounts')]
    public function testAPartnersAccountPassesOnlyWhileThePartnerIsOn(?string $partner, bool $passes): void
    {
        $user = (new User())->setUserDetails(null === $partner ? [] : ['oidc_partner' => $partner]);
        $checker = new AccountStatusChecker(new PartnerAccountGate(OidcProvidersFixture::withPartners(
            'https://login.example.test/realms/synaplan',
            OidcProvider::partner('acme', 'ACME', 'https://login.acme.example/realms/main', 'synaplan', 'test-partner-secret'),
            OidcProvider::partner('quiet', 'Quiet', 'https://login.quiet.example/realms/main', 'synaplan', 'test-partner-secret', enabled: false),
        )), new LocalTestAccountGate('prod'));

        if (!$passes) {
            $this->expectException(CustomUserMessageAccountStatusException::class);
            $this->expectExceptionMessage(AccountAccess::PARTNER_UNAVAILABLE_MESSAGE);
        }
        $checker->checkPreAuth($user);
        if ($passes) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function environments(): iterable
    {
        yield 'development' => ['dev', true];
        yield 'test' => ['test', false];
        yield 'production' => ['prod', false];
    }

    #[DataProvider('environments')]
    public function testALocalTestAccountPassesOnlyOnADevelopmentInstall(string $environment, bool $passes): void
    {
        $user = (new User())->setOrigin(AccountOrigin::System, AccountOrigin::REF_LOCAL_TEST);
        $checker = new AccountStatusChecker(new PartnerAccountGate(OidcProvidersFixture::none()), new LocalTestAccountGate($environment));

        if (!$passes) {
            $this->expectException(CustomUserMessageAccountStatusException::class);
            $this->expectExceptionMessage(AccountAccess::SUSPENDED_MESSAGE);
        }
        $checker->checkPreAuth($user);
        if ($passes) {
            $this->addToAssertionCount(1);
        }
    }
}
