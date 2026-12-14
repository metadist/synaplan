<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The account levels: which exist, in what order, which are paid, which can
 * be bought, and which an administrator may assign. Every list of levels in
 * the code is one of the constants below, so a level is added here and
 * nowhere else. {@see \App\Tests\Architecture\AccountLevelListsTest} fails
 * when a second list is written, and
 * {@see \App\Tests\Unit\Model\AccountLevelTest} keeps the constants in step
 * with each other.
 *
 * A level is stored as its code: on the account (BUSER.BUSERLEVEL) and in
 * each of its grants, both written by
 * {@see \App\Service\Iam\LevelGrantService}, and on a plan row and a
 * sign-up code. The OpenAPI enums read these constants, and the frontend
 * derives its lists from those enums
 * (`frontend/src/utils/accountLevels.ts`).
 *
 * A helper upper-cases what it is asked. A missing or unknown level never
 * wins. ANONYMOUS is a channel identity and is not part of the order.
 */
final class AccountLevel
{
    /** The level of an account that pays nothing and holds no grant. */
    public const FREE = 'NEW';

    /** The level without limits. It is granted, never bought. */
    public const ADMIN = 'ADMIN';

    /** A visitor on a channel (widget, WhatsApp, email) who has no account level. */
    public const ANONYMOUS = 'ANONYMOUS';

    /**
     * The Pro plan sold before the seats, shown as "Legacy Pro". The people
     * who hold it keep it; nobody can buy it again.
     */
    public const LEGACY_PRO = 'LPRO';

    /**
     * The rank of each level, lowest first.
     *
     * @var array<string, int>
     */
    public const RANK = [
        'NEW' => 0,
        'EDU' => 1,
        'CORE' => 2,
        'PRO' => 3,
        'LPRO' => 4,
        'TEAM' => 5,
        'BUSINESS' => 6,
        'ADMIN' => 7,
    ];

    /**
     * Every level, lowest first: the keys of {@see self::RANK}.
     *
     * @var list<string>
     */
    public const CODES = ['NEW', 'EDU', 'CORE', 'PRO', 'LPRO', 'TEAM', 'BUSINESS', 'ADMIN'];

    /**
     * The levels between NEW and ADMIN, lowest first. A subscription, a
     * store purchase, a sign-up code or an administrator gives one of them.
     * The seats are EDU, CORE and PRO. Legacy Pro ranks above PRO, so an
     * account that holds both keeps what it had.
     *
     * @var list<string>
     */
    public const PAID = ['EDU', 'CORE', 'PRO', 'LPRO', 'TEAM', 'BUSINESS'];

    /**
     * What an administrator, an integration, a sign-up code or a group
     * policy tier may give: NEW and the paid levels, never ADMIN.
     *
     * @var list<string>
     */
    public const ASSIGNABLE = [self::FREE, ...self::PAID];

    /**
     * The levels a new checkout may buy: every paid level but Legacy Pro.
     * Whether a plan is offered on this install is decided by
     * {@see \App\Service\Billing\PlanAvailability}.
     *
     * @var list<string>
     */
    public const SELLABLE = ['EDU', 'CORE', 'PRO', 'TEAM', 'BUSINESS'];

    /**
     * The seats: the plans one person buys for themselves. An account on
     * one of them reloads its usage budget where the other levels buy a
     * top-up ({@see \App\Service\Billing\Reload\ReloadOverview}).
     *
     * @var list<string>
     */
    public const SEATS = ['EDU', 'CORE', 'PRO'];

    /**
     * What a new sign-up code may promise: NEW and the levels that are
     * sold. A code written before the seats may still hold Legacy Pro, and
     * it is honoured.
     *
     * @var list<string>
     */
    public const FOR_NEW_CODES = [self::FREE, ...self::SELLABLE];

    /**
     * Every level above NEW, lowest first. A grant carries one of these, and
     * an account on one of them has the paid features while billing is on
     * ({@see \App\Service\Billing\PremiumFeatureGate}).
     *
     * @var list<string>
     */
    public const ABOVE_NEW = [...self::PAID, self::ADMIN];

    /**
     * Every value BUSER.BUSERLEVEL holds: ANONYMOUS, then the levels.
     *
     * @var list<string>
     */
    public const WITH_ANONYMOUS = [self::ANONYMOUS, ...self::CODES];

    /**
     * The name people read for each level.
     *
     * @var array<string, string>
     */
    private const NAMES = [
        'NEW' => 'New',
        'EDU' => 'EDU',
        'CORE' => 'CORE',
        'PRO' => 'PRO',
        'LPRO' => 'Legacy Pro',
        'TEAM' => 'Team',
        'BUSINESS' => 'Business',
        'ADMIN' => 'Admin',
    ];

    public static function known(string $level): bool
    {
        return isset(self::RANK[strtoupper($level)]);
    }

    /**
     * The position of a level in the order, 0 for NEW. -1 for a code that is
     * not a level, so it loses every comparison.
     */
    public static function rank(string $level): int
    {
        return self::RANK[strtoupper($level)] ?? -1;
    }

    /**
     * The highest of the given levels, upper-cased, or null when none of
     * them is a level.
     *
     * @param list<string> $levels
     */
    public static function highest(array $levels): ?string
    {
        $best = null;
        $rank = -1;
        foreach ($levels as $level) {
            $level = strtoupper($level);
            $next = self::RANK[$level] ?? -1;
            if ($next > $rank) {
                $rank = $next;
                $best = $level;
            }
        }

        return $best;
    }

    public static function isPaid(string $level): bool
    {
        return in_array(strtoupper($level), self::PAID, true);
    }

    public static function isSellable(string $level): bool
    {
        return in_array(strtoupper($level), self::SELLABLE, true);
    }

    public static function isSeat(string $level): bool
    {
        return in_array(strtoupper($level), self::SEATS, true);
    }

    /**
     * The name people read for a level, for example in a mail or on the
     * usage page. A code that is not a level is returned upper-cased.
     */
    public static function displayName(string $level): string
    {
        $level = strtoupper($level);

        return self::NAMES[$level] ?? $level;
    }
}
