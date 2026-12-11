<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\AccountLevel;
use PHPUnit\Framework\TestCase;

/**
 * The constants of the level registry are written out one by one, because
 * an OpenAPI attribute can only read a constant. These tests keep them in
 * step: a level that is added to one list and forgotten in another fails
 * here.
 */
final class AccountLevelTest extends TestCase
{
    public function testTheOrderIsTheSameInTheRankAndInTheCodes(): void
    {
        self::assertSame(AccountLevel::CODES, array_keys(AccountLevel::RANK));
        self::assertSame(array_keys(AccountLevel::CODES), array_values(AccountLevel::RANK), 'Ranks count up from 0 without a gap');
        self::assertSame(AccountLevel::FREE, AccountLevel::CODES[0]);
        self::assertSame(AccountLevel::ADMIN, AccountLevel::CODES[count(AccountLevel::CODES) - 1]);
    }

    public function testThePaidLevelsLieBetweenNewAndAdmin(): void
    {
        self::assertSame(array_slice(AccountLevel::CODES, 1, -1), AccountLevel::PAID);
    }

    public function testTheOtherListsAreBuiltFromThePaidLevels(): void
    {
        self::assertSame(['NEW', ...AccountLevel::PAID], AccountLevel::ASSIGNABLE);
        self::assertSame([...AccountLevel::PAID, 'ADMIN'], AccountLevel::ABOVE_NEW);
        self::assertSame(['ANONYMOUS', ...AccountLevel::CODES], AccountLevel::WITH_ANONYMOUS);
        self::assertSame([], array_diff(AccountLevel::SELLABLE, AccountLevel::PAID), 'Only a paid level is sold');
        self::assertSame(
            array_values(array_intersect(AccountLevel::PAID, AccountLevel::SELLABLE)),
            AccountLevel::SELLABLE,
            'The sellable levels keep the order of the levels',
        );
    }

    public function testTheLevelsOfToday(): void
    {
        self::assertSame(['NEW', 'EDU', 'CORE', 'PRO', 'LPRO', 'TEAM', 'BUSINESS', 'ADMIN'], AccountLevel::CODES);
        self::assertSame(['EDU', 'CORE', 'PRO', 'LPRO', 'TEAM', 'BUSINESS'], AccountLevel::PAID);
        self::assertSame(['EDU', 'CORE', 'PRO', 'TEAM', 'BUSINESS'], AccountLevel::SELLABLE);
    }

    public function testLegacyProIsPaidAndAssignableAndNeverSold(): void
    {
        self::assertSame('LPRO', AccountLevel::LEGACY_PRO);
        self::assertTrue(AccountLevel::isPaid(AccountLevel::LEGACY_PRO));
        self::assertContains(AccountLevel::LEGACY_PRO, AccountLevel::ASSIGNABLE, 'An administrator may give it back to an account');
        self::assertFalse(AccountLevel::isSellable(AccountLevel::LEGACY_PRO));
        self::assertSame([AccountLevel::LEGACY_PRO], array_values(array_diff(AccountLevel::PAID, AccountLevel::SELLABLE)), 'It is the only paid level that is not sold');
        self::assertGreaterThan(AccountLevel::rank('PRO'), AccountLevel::rank(AccountLevel::LEGACY_PRO), 'An account that holds both keeps what it had');
        self::assertLessThan(AccountLevel::rank('TEAM'), AccountLevel::rank(AccountLevel::LEGACY_PRO));
    }

    public function testTheSeatsAreTheThreeLowestLevelsThatAreSold(): void
    {
        self::assertSame(['EDU', 'CORE', 'PRO'], AccountLevel::SEATS);
        self::assertSame(array_slice(AccountLevel::SELLABLE, 0, 3), AccountLevel::SEATS, 'A seat is sold, and the seats keep the order of the levels');

        $seats = [];
        foreach ([...AccountLevel::WITH_ANONYMOUS, 'GOLD'] as $level) {
            $seats[$level] = AccountLevel::isSeat($level);
        }
        self::assertSame(
            ['ANONYMOUS' => false, 'NEW' => false, 'EDU' => true, 'CORE' => true, 'PRO' => true, 'LPRO' => false, 'TEAM' => false, 'BUSINESS' => false, 'ADMIN' => false, 'GOLD' => false],
            $seats,
        );
        self::assertTrue(AccountLevel::isSeat('edu'));
    }

    public function testANewSignupCodeCarriesNewOrALevelThatIsSold(): void
    {
        self::assertSame(['NEW', ...AccountLevel::SELLABLE], AccountLevel::FOR_NEW_CODES);
        self::assertNotContains(AccountLevel::LEGACY_PRO, AccountLevel::FOR_NEW_CODES);
    }

    public function testALookupUpperCasesAndAnUnknownCodeNeverWins(): void
    {
        self::assertTrue(AccountLevel::known('team'));
        self::assertFalse(AccountLevel::known('ANONYMOUS'));
        self::assertFalse(AccountLevel::known('GOLD'));
        self::assertSame(5, AccountLevel::rank('team'));
        self::assertSame(-1, AccountLevel::rank('GOLD'));
        self::assertSame('BUSINESS', AccountLevel::highest(['pro', 'GOLD', 'business', 'NEW']));
        self::assertNull(AccountLevel::highest(['GOLD', 'ANONYMOUS']));
        self::assertNull(AccountLevel::highest([]));
    }

    public function testWhichLevelsArePaidAndWhichAreSold(): void
    {
        $paid = [];
        $sellable = [];
        foreach ([...AccountLevel::WITH_ANONYMOUS, 'GOLD'] as $level) {
            $paid[$level] = AccountLevel::isPaid($level);
            $sellable[$level] = AccountLevel::isSellable($level);
        }
        $expected = ['ANONYMOUS' => false, 'NEW' => false, 'EDU' => true, 'CORE' => true, 'PRO' => true, 'LPRO' => true, 'TEAM' => true, 'BUSINESS' => true, 'ADMIN' => false, 'GOLD' => false];

        self::assertSame($expected, $paid);
        $expected['LPRO'] = false;
        self::assertSame($expected, $sellable, 'Sold is paid without Legacy Pro');
        self::assertTrue(AccountLevel::isPaid('pro'));
        self::assertTrue(AccountLevel::isSellable('pro'));
    }

    public function testEveryLevelHasANameAndAnUnknownCodeIsShownAsItIs(): void
    {
        $names = [];
        foreach (AccountLevel::CODES as $level) {
            $names[$level] = AccountLevel::displayName($level);
        }

        self::assertSame(
            ['NEW' => 'New', 'EDU' => 'EDU', 'CORE' => 'CORE', 'PRO' => 'PRO', 'LPRO' => 'Legacy Pro', 'TEAM' => 'Team', 'BUSINESS' => 'Business', 'ADMIN' => 'Admin'],
            $names,
        );
        self::assertSame('Legacy Pro', AccountLevel::displayName('lpro'));
        self::assertSame('Team', AccountLevel::displayName('team'));
        self::assertSame('GOLD', AccountLevel::displayName('gold'));
    }
}
