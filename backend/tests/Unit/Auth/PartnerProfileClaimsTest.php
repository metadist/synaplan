<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Service\Auth\Provider\OidcPartnerPlan;
use App\Service\Auth\Provider\OidcProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the userinfo endpoint may add to a sign-in partner's access token.
 */
final class PartnerProfileClaimsTest extends TestCase
{
    private const SUBJECT = 'ada-sub';

    private const USERINFO = [
        'sub' => self::SUBJECT,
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
            array_keys($this->partner()->profileFrom(self::USERINFO, self::SUBJECT)),
        );
    }

    public function testAProfileClaimThatDecidesARoleOrAGroupIsLeftToTheAccessToken(): void
    {
        $byUserName = $this->partner(managerRole: 'partner-admin', managerClaim: 'roles, preferred_username')->profileFrom(self::USERINFO, self::SUBJECT);
        self::assertArrayNotHasKey('preferred_username', $byUserName, 'A refresh reads the role from the access token alone, so the sign-in does too.');
        self::assertArrayHasKey('email', $byUserName);

        $byLocale = $this->partner(groupsClaim: 'groups,locale.teams')->profileFrom(self::USERINFO, self::SUBJECT);
        self::assertArrayNotHasKey('locale', $byLocale);
        self::assertArrayHasKey('preferred_username', $byLocale);

        self::assertArrayHasKey(
            'preferred_username',
            $this->partner(managerClaim: 'preferred_username')->profileFrom(self::USERINFO, self::SUBJECT),
            'Without a role to look for, the claim decides nothing.',
        );
    }

    public function testADefaultRoleClaimTakesNoProfileClaimAway(): void
    {
        self::assertCount(5, $this->partner(managerRole: 'partner-admin')->profileFrom(self::USERINFO, self::SUBJECT));
    }

    public function testAnAnswerAboutAnotherSubjectAddsNothing(): void
    {
        $partner = $this->partner();

        self::assertSame([], $partner->profileFrom(['sub' => 'another-sub'] + self::USERINFO, self::SUBJECT));
        self::assertSame([], $partner->profileFrom(['sub' => 'ADA-SUB'] + self::USERINFO, self::SUBJECT), 'A subject is compared byte for byte.');
        self::assertSame([], $partner->profileFrom(array_diff_key(self::USERINFO, ['sub' => true]), self::SUBJECT), 'An answer that names no subject is nobody\'s.');
        self::assertSame([], $partner->profileFrom(['sub' => 7] + self::USERINFO, 7), 'A subject is a string.');
        self::assertSame([], $partner->profileFrom(['sub' => ''] + self::USERINFO, ''));
        self::assertSame([], $partner->profileFrom(self::USERINFO, null));
    }

    public function testThePlanAPartnerPaysForIsTheTokensToSayNotUserinfos(): void
    {
        $plan = new OidcPartnerPlan(true, 'EDU', '', 'preferred_username', 'locale');

        $profile = $this->partner(plan: $plan)->profileFrom(self::USERINFO, self::SUBJECT);

        self::assertSame(['email', 'email_verified', 'name'], array_keys($profile));
        self::assertSame('EDU', $plan->levelFor($profile), 'Userinfo raises no level: the entry\'s level stays.');
    }

    private function partner(string $groupsClaim = '', string $managerRole = '', string $managerClaim = '', OidcPartnerPlan $plan = new OidcPartnerPlan()): OidcProvider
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
            plan: $plan,
        );
    }
}
