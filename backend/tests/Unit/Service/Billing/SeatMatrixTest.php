<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\User;
use App\Exception\ApiKeyPlanRequiredException;
use App\Model\AccountLevel;
use App\Repository\ConfigRepository;
use App\Repository\GroupConfigRepository;
use App\Repository\ModelRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\UserLevelGrantRepository;
use App\Repository\UserRepository;
use App\Repository\VerificationTokenRepository;
use App\Seed\RateLimitConfigSeeder;
use App\Seed\SubscriptionPlanSeeder;
use App\Service\Admin\AdminPeopleAccountService;
use App\Service\Billing\BillingService;
use App\Service\Billing\LegacyPriceSlot;
use App\Service\Billing\PlanAvailability;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\Reload\ReloadLimits;
use App\Service\Billing\StripePriceMap;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Email\InternalEmailService;
use App\Service\Email\MailerConfig;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\UserLifecycleService;
use App\Tests\Support\BillingSettingsDoubles;
use App\Tests\Support\MemoryLevelGrants;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The offer, one row per level: what an account on that level is, in every
 * place that asks.
 *
 * A seat must not be paid in one place and free in another. So each column
 * is answered by the code that decides it for real: the limits level by the
 * account, the paid features and the API key by the feature gate, the
 * policy tier by the group policy, what an administrator may give by the
 * people service, what is sold by the plan availability, the limit group
 * and the included budget by the two seeders, the default reload by the
 * reload limits. Billing is switched on and every price slot holds a price,
 * so "sold" says what the code can ever sell.
 *
 * {@see self::SEATS} is the table. A change of the offer edits it in the
 * same commit.
 */
final class SeatMatrixTest extends TestCase
{
    use BillingSettingsDoubles;
    use MemoryLevelGrants;

    /**
     * Per level, lowest first:
     * - limits: the level its limits are read from
     * - paid: it holds the paid features while billing is on
     * - keys: it may create an API key while billing is on
     * - tier: a group policy may set it as the limits tier
     * - give: an administrator may give it to a new account
     * - sold: a new checkout may buy it
     * - group: it has a limit group of its own (`RATELIMITS_<LEVEL>`)
     * - name: what people read
     * - budget: the included budget a month, in euros, of the plan row a new
     *   install gets, null when no row is created for it
     * - reload: the reload amount in whole euros of a person who chose none,
     *   null when the level has no default reload: its accounts reload only
     *   an amount they chose themselves
     *
     * @var array<string, array{limits: string, paid: bool, keys: bool, tier: bool, give: bool, sold: bool, group: bool, name: string, budget: ?string, reload: ?int}>
     */
    private const SEATS = [
        'NEW' => ['limits' => 'NEW', 'paid' => false, 'keys' => false, 'tier' => true, 'give' => true, 'sold' => false, 'group' => true, 'name' => 'New', 'budget' => null, 'reload' => null],
        'EDU' => ['limits' => 'EDU', 'paid' => true, 'keys' => true, 'tier' => true, 'give' => true, 'sold' => true, 'group' => true, 'name' => 'EDU', 'budget' => '3.00', 'reload' => 10],
        'CORE' => ['limits' => 'CORE', 'paid' => true, 'keys' => true, 'tier' => true, 'give' => true, 'sold' => true, 'group' => true, 'name' => 'CORE', 'budget' => '10.00', 'reload' => 30],
        'PRO' => ['limits' => 'PRO', 'paid' => true, 'keys' => true, 'tier' => true, 'give' => true, 'sold' => true, 'group' => true, 'name' => 'PRO', 'budget' => '20.00', 'reload' => 50],
        'LPRO' => ['limits' => 'LPRO', 'paid' => true, 'keys' => true, 'tier' => true, 'give' => true, 'sold' => false, 'group' => true, 'name' => 'Legacy Pro', 'budget' => null, 'reload' => null],
        'TEAM' => ['limits' => 'TEAM', 'paid' => true, 'keys' => true, 'tier' => true, 'give' => true, 'sold' => true, 'group' => true, 'name' => 'Team', 'budget' => '30.00', 'reload' => null],
        'BUSINESS' => ['limits' => 'BUSINESS', 'paid' => true, 'keys' => true, 'tier' => true, 'give' => true, 'sold' => true, 'group' => true, 'name' => 'Business', 'budget' => '60.00', 'reload' => null],
        'ADMIN' => ['limits' => 'ADMIN', 'paid' => true, 'keys' => true, 'tier' => false, 'give' => false, 'sold' => false, 'group' => false, 'name' => 'Admin', 'budget' => null, 'reload' => null],
    ];

    public function testTheTableHasOneRowPerLevelInTheOrderOfTheRegistry(): void
    {
        self::assertSame(AccountLevel::CODES, array_keys(self::SEATS));
    }

    public function testEveryLevelAnswersTheSameInEveryPlace(): void
    {
        $prices = new StripePriceMap([
            'EDU' => 'price_test_edu',
            'CORE' => 'price_test_core',
            'PRO' => 'price_test_pro',
            'LPRO' => 'price_test_lpro',
            'TEAM' => 'price_test_team',
            'BUSINESS' => 'price_test_business',
        ]);
        $billing = new BillingService('sk_test_valid_key', $prices);
        $gate = new PremiumFeatureGate($billing);
        $plans = new PlanAvailability(
            $billing,
            $this->createStub(SubscriptionRepository::class),
            $prices,
            new LegacyPriceSlot($prices, $this->createStub(UserLevelGrantRepository::class)),
            $this->appOnlyPlans(),
        );
        $reload = new ReloadLimits($this->billingSettings(), new NullLogger());
        $limitGroups = $this->seededLimitGroups();
        $budgets = $this->seededBudgets();

        $seats = [];
        foreach (AccountLevel::CODES as $level) {
            $seats[$level] = [
                'limits' => $this->user($level)->getRateLimitLevel(),
                'paid' => $gate->isUnlockedForLevel($level),
                'keys' => $this->mayCreateAnApiKey($gate, $level),
                'tier' => $this->accepts(fn () => $this->policy()->validateStoredValue('RATELIMITS', 'TIER', $level)),
                // The password is too short on purpose: a level that passes is stopped by the next check.
                'give' => $this->accepts(
                    fn () => $this->people()->create($this->user('ADMIN'), 'ada@example.com', 'Ada', $level, 'short', '127.0.0.1'),
                    'Password must be',
                ),
                'sold' => $plans->isPurchasable($level),
                'group' => in_array('RATELIMITS_'.$level, $limitGroups, true),
                'name' => AccountLevel::displayName($level),
                'budget' => $budgets[$level] ?? null,
                'reload' => $reload->defaultEurFor($level),
            ];
        }

        self::assertSame(self::SEATS, $seats);
    }

    /**
     * An administrator may set every level on an existing account, ADMIN
     * included. This is how a support case gets Legacy Pro back.
     */
    public function testAnAdministratorMaySetEveryLevelOnAnAccount(): void
    {
        foreach (AccountLevel::CODES as $level) {
            $account = $this->user('NEW');

            $this->levelGrants()->assignFromAdministrator($account, $level, 1);

            self::assertSame($level, $account->getUserLevel());
        }
    }

    /**
     * The seats are told apart by more than their code: each has its own
     * limit group, and every paid level is above the free one and below
     * ADMIN in the order.
     */
    public function testEveryPaidLevelRanksBetweenNewAndAdmin(): void
    {
        foreach (AccountLevel::PAID as $level) {
            self::assertGreaterThan(AccountLevel::rank('NEW'), AccountLevel::rank($level));
            self::assertLessThan(AccountLevel::rank('ADMIN'), AccountLevel::rank($level));
        }
        self::assertGreaterThan(AccountLevel::rank('PRO'), AccountLevel::rank('LPRO'), 'A legacy account never loses a comparison to the new PRO');
        self::assertLessThan(AccountLevel::rank('TEAM'), AccountLevel::rank('LPRO'));
    }

    private function mayCreateAnApiKey(PremiumFeatureGate $gate, string $level): bool
    {
        $user = $this->user($level);
        $user->setEmailVerified(true);
        try {
            $gate->assertApiKeysAllowed($user);
        } catch (ApiKeyPlanRequiredException) {
            return false;
        }

        return true;
    }

    /**
     * True when the call returns, or when it fails only with the message
     * of the check that follows the level check.
     */
    private function accepts(callable $call, ?string $laterCheck = null): bool
    {
        try {
            $call();
        } catch (\InvalidArgumentException $e) {
            return null !== $laterCheck && str_starts_with($e->getMessage(), $laterCheck);
        }

        return true;
    }

    /**
     * The limit groups a new install is seeded with.
     *
     * @return list<string>
     */
    private function seededLimitGroups(): array
    {
        /** @var \ArrayObject<int, string> $groups */
        $groups = new \ArrayObject();
        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $_sql, array $params) use ($groups): int {
                $groups->append((string) $params[1]);

                return 1;
            },
        );

        (new RateLimitConfigSeeder($connection))->seed();

        return array_values(array_unique($groups->getArrayCopy()));
    }

    /**
     * The included budget a month of each plan row a new install is seeded with.
     *
     * @return array<string, string> level to euros
     */
    private function seededBudgets(): array
    {
        /** @var \ArrayObject<string, string> $budgets */
        $budgets = new \ArrayObject();
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $connection->method('fetchAssociative')->willReturn(false);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $_sql, array $params) use ($budgets): int {
                $budgets[(string) $params['level']] = (string) $params['budget_monthly'];

                return 1;
            },
        );

        (new SubscriptionPlanSeeder($connection))->seed();

        return $budgets->getArrayCopy();
    }

    private function user(string $level): User
    {
        $user = new User();
        $user->setMail('seat@test.synaplan.com');
        $user->setUserLevel($level);
        $user->setCreated(date('Y-m-d H:i:s'));
        $user->setPaymentDetails([]);

        return $user;
    }

    private function policy(): GroupPolicyService
    {
        return new GroupPolicyService(
            $this->createStub(LayeredConfigResolver::class),
            $this->createStub(GroupConfigRepository::class),
            $this->createStub(ConfigRepository::class),
            $this->createStub(ModelRepository::class),
            $this->createStub(AuditLogWriter::class),
        );
    }

    private function people(): AdminPeopleAccountService
    {
        return new AdminPeopleAccountService(
            $this->createStub(UserRepository::class),
            $this->createStub(UserLifecycleService::class),
            $this->createStub(VerificationTokenRepository::class),
            $this->createStub(InternalEmailService::class),
            $this->createStub(MailerConfig::class),
            $this->createStub(AuditLogWriter::class),
            $this->levelGrants(),
            $this->createStub(EntityManagerInterface::class),
        );
    }
}
