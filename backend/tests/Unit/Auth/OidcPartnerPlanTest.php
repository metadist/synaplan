<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Service\Auth\Provider\OidcPartnerPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OidcPartnerPlanTest extends TestCase
{
    public function testTheEntryDecidesWhileTheTokenSendsNothingUsable(): void
    {
        $plan = new OidcPartnerPlan(true, 'EDU', 'https://portal.acme.example/', 'synaplan_level', 'synaplan_account_url');

        self::assertSame('EDU', $plan->levelFor([]));
        self::assertSame('EDU', $plan->levelFor(['synaplan_level' => 'ADMIN']), 'A token never names a level nobody can buy.');
        self::assertSame('EDU', $plan->levelFor(['synaplan_level' => ['PRO']]));
        self::assertSame('https://portal.acme.example/', $plan->accountUrlFor([]));
        self::assertSame('https://portal.acme.example/', $plan->accountUrlFor(['synaplan_account_url' => 'javascript:alert(1)']));
        self::assertSame('https://portal.acme.example/', $plan->accountUrlFor(['synaplan_account_url' => 'http://portal.acme.example/u/7']));
    }

    public function testTheTokenNamesThePersonsOwnLevelAndAddress(): void
    {
        $plan = new OidcPartnerPlan(true, 'EDU', '', 'synaplan_level', 'synaplan_account_url');
        $claims = ['synaplan_level' => ' pro ', 'synaplan_account_url' => ' https://portal.acme.example/u/7 '];

        self::assertSame('PRO', $plan->levelFor($claims));
        self::assertSame('https://portal.acme.example/u/7', $plan->accountUrlFor($claims));
        self::assertNull($plan->accountUrlFor([]), 'No address in the entry and none in the token: no link.');
    }

    public function testAClaimTheEntryDoesNotNameIsNeverRead(): void
    {
        $plan = new OidcPartnerPlan(true, 'CORE', 'https://portal.acme.example/');

        self::assertSame('CORE', $plan->levelFor(['' => 'PRO', 'synaplan_level' => 'PRO']));
        self::assertSame('https://portal.acme.example/', $plan->accountUrlFor(['' => 'https://evil.example/', 'synaplan_account_url' => 'https://evil.example/']));
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function addresses(): iterable
    {
        yield 'https' => ['https://portal.acme.example/account?u=7#top', false, true];
        yield 'http in production' => ['http://portal.acme.example/', false, false];
        yield 'http in development' => ['http://localhost:9000/', true, true];
        yield 'a script' => ['javascript:alert(1)', true, false];
        yield 'data' => ['data:text/html,x', true, false];
        yield 'no scheme' => ['portal.acme.example/account', true, false];
        yield 'no host' => ['https:///account', true, false];
        yield 'a user part' => ['https://user:secret@portal.acme.example/', true, false];
        yield 'a space' => ['https://portal.acme.example/a b', true, false];
        yield 'a line break' => ["https://portal.acme.example/\nx", true, false];
        yield 'a quote' => ['https://portal.acme.example/"onmouseover="x', true, false];
        yield 'too long' => ['https://portal.acme.example/'.str_repeat('a', 500), true, false];
        yield 'empty' => ['', true, false];
    }

    #[DataProvider('addresses')]
    public function testOnlyAWebAddressABrowserMayOpenCounts(string $url, bool $allowHttp, bool $usable): void
    {
        self::assertSame($usable, OidcPartnerPlan::isAccountUrl($url, $allowHttp));
    }
}
