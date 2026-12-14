<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\AccountActivityChannel;
use App\Model\AdminUserSort;
use PHPUnit\Framework\TestCase;

/**
 * The OpenAPI enums of `GET /api/v1/admin/users` read these constants, so
 * they list exactly the cases.
 */
final class AccountActivityChannelTest extends TestCase
{
    public function testTheChannelValuesAreTheCases(): void
    {
        self::assertSame(array_column(AccountActivityChannel::cases(), 'value'), AccountActivityChannel::VALUES);
    }

    public function testEveryChannelFitsTheColumn(): void
    {
        foreach (AccountActivityChannel::VALUES as $value) {
            self::assertLessThanOrEqual(16, strlen($value), $value);
        }
    }

    public function testTheSortValuesAreTheCases(): void
    {
        self::assertSame(array_column(AdminUserSort::cases(), 'value'), AdminUserSort::VALUES);
    }

    public function testAMissingOrUnknownSortIsTheNewestAccountFirst(): void
    {
        self::assertSame(AdminUserSort::Newest, AdminUserSort::fromQuery(null));
        self::assertSame(AdminUserSort::Newest, AdminUserSort::fromQuery('lastactive'));
        self::assertSame(AdminUserSort::Newest, AdminUserSort::fromQuery(['lastActive']));
        self::assertSame(AdminUserSort::LastActive, AdminUserSort::fromQuery('lastActive'));
        self::assertSame(AdminUserSort::Inactive, AdminUserSort::fromQuery('inactive'));
    }
}
