<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Service\Auth\Provider\OidcProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the userinfo endpoint may add to a sign-in partner's access token.
 */
final class PartnerProfileClaimsTest extends TestCase
{
    private const USERINFO = [
        'sub' => 'another-sub',
        'email' => 'ada@acme.example',
        'email_verified' => true,
        'preferred_username' => 'partner-admin',
        'name' => 'Ada',
        'locale' => 'de',
        'roles' => ['partner-admin'],
        'groups' => ['staff'],
        'realm_access' => ['roles' => ['partner-admin']],
    ];

    public function testUserinfoSaysWhoThePersonIsAndNothingElse(): void
    {
        self::assertSame(
            ['email', 'email_verified', 'preferred_username', 'name', 'locale'],
            array_keys($this->partner()->profileFrom(self::USERINFO)),
        );
    }

    public function testAProfileClaimThatDecidesARoleOrAGroupIsLeftToTheAccessToken(): void
    {
        $byUserName = $this->partner(managerRole: 'partner-admin', managerClaim: 'roles, preferred_username')->profileFrom(self::USERINFO);
        self::assertArrayNotHasKey('preferred_username', $byUserName, 'A refresh reads the role from the access token alone, so the sign-in does too.');
        self::assertArrayHasKey('email', $byUserName);

        $byLocale = $this->partner(groupsClaim: 'groups,locale.teams')->profileFrom(self::USERINFO);
        self::assertArrayNotHasKey('locale', $byLocale);
        self::assertArrayHasKey('preferred_username', $byLocale);

        self::assertArrayHasKey(
            'preferred_username',
            $this->partner(managerClaim: 'preferred_username')->profileFrom(self::USERINFO),
            'Without a role to look for, the claim decides nothing.',
        );
    }

    public function testADefaultRoleClaimTakesNoProfileClaimAway(): void
    {
        self::assertCount(5, $this->partner(managerRole: 'partner-admin')->profileFrom(self::USERINFO));
    }

    private function partner(string $groupsClaim = '', string $managerRole = '', string $managerClaim = ''): OidcProvider
    {
        return OidcProvider::partner(
            'acme',
            'ACME',
            'https://login.acme.example/realms/main',
            'synaplan.app',
            'test-partner-acme-secret',
            groupsClaim: $groupsClaim,
            managerRole: $managerRole,
            managerClaim: $managerClaim,
        );
    }
}
