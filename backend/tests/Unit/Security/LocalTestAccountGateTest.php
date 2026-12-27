<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\User;
use App\Model\AccountOrigin;
use App\Security\LocalTestAccountGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A local test account has a password that is written in the documentation,
 * so it must open nothing outside a development install.
 */
final class LocalTestAccountGateTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function environments(): iterable
    {
        yield 'development' => ['dev', true];
        yield 'test' => ['test', false];
        yield 'production' => ['prod', false];
        yield 'a spelling the kernel never uses' => ['DEV', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('environments')]
    public function testALocalTestAccountIsAdmittedOnlyOnADevelopmentInstall(string $environment, bool $admitted): void
    {
        $gate = new LocalTestAccountGate($environment);
        $account = (new User())->setOrigin(AccountOrigin::System, AccountOrigin::REF_LOCAL_TEST);

        self::assertSame($admitted, $gate->isLocalInstall());
        self::assertSame($admitted, $gate->admits($account));
    }

    /**
     * @return iterable<string, array{AccountOrigin, string|null}>
     */
    public static function otherAccounts(): iterable
    {
        yield 'a sign-up' => [AccountOrigin::Signup, 'email'];
        yield 'a sign-up that names the reference' => [AccountOrigin::Signup, AccountOrigin::REF_LOCAL_TEST];
        yield 'an account an administrator added' => [AccountOrigin::Admin, '1'];
        yield 'a demo account of the fixtures' => [AccountOrigin::System, 'fixture'];
        yield 'a system account without a reference' => [AccountOrigin::System, null];
        yield 'an account from before origins' => [AccountOrigin::Unknown, null];
    }

    #[DataProvider('otherAccounts')]
    public function testEveryOtherAccountIsAdmittedEverywhere(AccountOrigin $origin, ?string $ref): void
    {
        $account = (new User())->setOrigin($origin, $ref);

        self::assertFalse(LocalTestAccountGate::covers($account));
        foreach (['dev', 'test', 'prod'] as $environment) {
            self::assertTrue((new LocalTestAccountGate($environment))->admits($account), $environment);
        }
    }

    public function testTheAddressAloneDoesNotMakeALocalTestAccount(): void
    {
        $account = (new User())->setMail('edu@synaplan.com')->setOrigin(AccountOrigin::Signup, 'email');

        self::assertFalse(LocalTestAccountGate::covers($account));
        self::assertTrue((new LocalTestAccountGate('prod'))->admits($account));
    }
}
