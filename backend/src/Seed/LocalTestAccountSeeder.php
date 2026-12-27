<?php

declare(strict_types=1);

namespace App\Seed;

use App\Entity\User;
use App\Model\AccountLevel;
use App\Model\AccountOrigin;
use App\Repository\UserRepository;
use App\Security\LocalTestAccountGate;
use App\Service\Billing\BillingService;
use App\Service\Iam\UserLifecycleService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Adds one test account per seat (EDU, CORE, PRO) to a development install
 * that runs with billing on, so a plan can be walked as the person who
 * holds it.
 *
 * Nothing is added:
 * - outside the `dev` environment. Production never gets these accounts,
 *   and {@see LocalTestAccountGate} refuses one that reached it anyway;
 * - unless `SEED_DEMO_DATA` is `true`, which the development compose file
 *   sets. The accounts are demo data with a documented password, so the
 *   switch that keeps the demo users out keeps these out too, and an
 *   install that never set it gets none;
 * - while billing is off: without it every level has the same access, so a
 *   seat account would show nothing a New account does not;
 * - to a database without accounts: that install is waiting for its
 *   first-run setup, and an account would end it.
 *
 * An address that exists is left as it is, whoever made it. Delete the
 * account under People → Users and run `app:seed` to get a fresh one.
 *
 * Outside `dev` the seeder suspends a local test account it finds: a row
 * that came with a restored dump. The gate already refuses its sign-in.
 * The suspension closes what works without a session too: its widget, its
 * saved tasks, mail and messages sent to it. A development install does
 * not open such an account again by itself.
 *
 * The level is a grant from an administrator, written by
 * {@see UserLifecycleService}. The included budget comes from the plan row
 * of the level (BSUBSCRIPTIONS), like for every other account on it.
 *
 * It runs before {@see BundledPluginSeeder}, so a new test account gets
 * the bundled plugins on the same run.
 */
#[AsTaggedItem(priority: 17)]
final readonly class LocalTestAccountSeeder implements SeederInterface
{
    /** The domain of the test addresses: `edu@…`, `core@…`, `pro@…`. */
    public const DOMAIN = 'synaplan.com';

    /** Appended to the lower-cased level to make the password: `edu123`. */
    public const PASSWORD_SUFFIX = '123';

    /** The one value of `SEED_DEMO_DATA` that asks for demo accounts. */
    public const DEMO_DATA_ON = 'true';

    private const LABEL = 'local_test_accounts';

    public function __construct(
        private UserRepository $users,
        private UserLifecycleService $lifecycle,
        private BillingService $billing,
        private LocalTestAccountGate $gate,
        private LoggerInterface $logger,
        #[Autowire(env: 'default::SEED_DEMO_DATA')]
        private ?string $demoData = null,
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
        return 'BUSER — one test account per seat; dev with billing on only, a stray one is suspended elsewhere';
    }

    public function seed(): SeedResult
    {
        if (!$this->gate->isLocalInstall()) {
            return $this->suspendStrays();
        }
        if (self::DEMO_DATA_ON !== $this->demoData || !$this->billing->isEnabled() || 0 === $this->users->countAll()) {
            return new SeedResult(self::LABEL, inserted: 0);
        }

        $inserted = 0;
        $skipped = 0;
        $notes = [];
        // One account per seat; an address that is taken is never written to.
        foreach (AccountLevel::SEATS as $level) {
            $mail = self::mailOf($level);
            $taken = $this->users->findByEmail($mail);
            if (null !== $taken) {
                ++$skipped;
                if (LocalTestAccountGate::covers($taken) && !$taken->canSignIn()) {
                    $notes[] = sprintf('%s is closed (%s). Open it under People → Users, or delete it and run app:seed.', $mail, $taken->getAccountStatus());
                }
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

        return new SeedResult(self::LABEL, inserted: $inserted, skipped: $skipped, notes: $notes);
    }

    /**
     * Suspends each local test account of an install that is not a
     * development install. An account that is closed already stays as it is.
     */
    private function suspendStrays(): SeedResult
    {
        $notes = [];
        foreach ($this->users->findByOrigin(AccountOrigin::System, AccountOrigin::REF_LOCAL_TEST) as $stray) {
            if (!$stray->canSignIn()) {
                continue;
            }

            $stray->setAccountStatus(User::ACCOUNT_STATUS_SUSPENDED);
            $this->users->save($stray);
            $this->logger->warning('Suspended a local test account outside a development install', [
                'user_id' => $stray->getId(),
            ]);
            $notes[] = sprintf('Suspended the local test account #%d: it belongs to a development install only.', (int) $stray->getId());
        }

        return new SeedResult(self::LABEL, inserted: 0, updated: count($notes), notes: $notes);
    }
}
