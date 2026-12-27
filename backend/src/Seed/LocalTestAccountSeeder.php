<?php

declare(strict_types=1);

namespace App\Seed;

use App\Model\AccountLevel;
use App\Model\AccountOrigin;
use App\Repository\UserRepository;
use App\Security\LocalTestAccountGate;
use App\Service\Billing\BillingService;
use App\Service\Iam\UserLifecycleService;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Adds one test account per seat (EDU, CORE, PRO) to a development install
 * that runs with billing on, so a plan can be walked as the person who
 * holds it.
 *
 * Nothing is added:
 * - outside the `dev` environment. Production never gets these accounts,
 *   and {@see LocalTestAccountGate} refuses one that reached it anyway;
 * - while billing is off: without it every level has the same access, so a
 *   seat account would show nothing a New account does not;
 * - to a database without accounts: that install is waiting for its
 *   first-run setup, and an account would end it.
 *
 * An address that exists is left as it is, whoever made it. Delete the
 * account under People → Users and run `app:seed` to get a fresh one.
 *
 * The level is a grant from an administrator, written by
 * {@see UserLifecycleService}. The included budget comes from the plan row
 * of the level (BSUBSCRIPTIONS), like for every other account on it.
 */
#[AsTaggedItem(priority: 5)]
final readonly class LocalTestAccountSeeder implements SeederInterface
{
    /** The domain of the test addresses: `edu@…`, `core@…`, `pro@…`. */
    public const DOMAIN = 'synaplan.com';

    /** Appended to the lower-cased level to make the password: `edu123`. */
    public const PASSWORD_SUFFIX = '123';

    private const LABEL = 'local_test_accounts';

    public function __construct(
        private UserRepository $users,
        private UserLifecycleService $lifecycle,
        private BillingService $billing,
        private LocalTestAccountGate $gate,
    ) {
    }

    /** The sign-in address of the test account of a seat. */
    public static function mailOf(string $level): string
    {
        return strtolower($level).'@'.self::DOMAIN;
    }

    /** The password of the test account of a seat. Public on purpose: the account works on a development install only. */
    public static function passwordOf(string $level): string
    {
        return strtolower($level).self::PASSWORD_SUFFIX;
    }

    public function label(): string
    {
        return 'local-test-accounts';
    }

    public function description(): string
    {
        return 'BUSER — one test account per seat; dev with billing on only, no-op in prod';
    }

    public function seed(): SeedResult
    {
        if (!$this->gate->isLocalInstall() || !$this->billing->isEnabled() || 0 === $this->users->countAll()) {
            return new SeedResult(self::LABEL, inserted: 0);
        }

        $inserted = 0;
        $skipped = 0;
        // One account per seat; an address that is taken is never written to.
        foreach (AccountLevel::SEATS as $level) {
            $mail = self::mailOf($level);
            if (null !== $this->users->findByEmail($mail)) {
                ++$skipped;
                continue;
            }

            $this->lifecycle->createUser(
                email: $mail,
                plainPassword: self::passwordOf($level),
                userLevel: $level,
                emailVerified: true,
                userDetails: ['firstName' => AccountLevel::displayName($level), 'lastName' => 'Test'],
                origin: AccountOrigin::System,
                originRef: AccountOrigin::REF_LOCAL_TEST,
            );
            ++$inserted;
        }

        return new SeedResult(self::LABEL, inserted: $inserted, skipped: $skipped);
    }
}
