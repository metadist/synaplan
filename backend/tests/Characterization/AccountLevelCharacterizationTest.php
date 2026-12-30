<?php

declare(strict_types=1);

namespace App\Tests\Characterization;

use App\Command\InstallPluginForVerifiedUsersCommand;
use App\Entity\SignupCode;
use App\Entity\User;
use App\Repository\ApiKeyRepository;
use App\Repository\AuditLogEntryRepository;
use App\Repository\ComputeRunRepository;
use App\Repository\ComputeWorkspaceRepository;
use App\Repository\ConfigRepository;
use App\Repository\ExternalIdentityRepository;
use App\Repository\FileRepository;
use App\Repository\GroupConfigRepository;
use App\Repository\ModelRepository;
use App\Repository\SignupCodeRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\UserLevelGrantRepository;
use App\Repository\UserRepository;
use App\Repository\VerificationTokenRepository;
use App\Seed\BundledPluginSeeder;
use App\Service\Admin\AdminPeopleAccountService;
use App\Service\Admin\AdminUserProvisioningService;
use App\Service\Auth\RegistrationConfig;
use App\Service\Auth\SignupAdmission;
use App\Service\Auth\SignupAnomalyAlert;
use App\Service\Auth\SignupBlockedException;
use App\Service\Billing\BillingService;
use App\Service\Billing\CostBudgetCalculator;
use App\Service\Billing\LegacyPriceSlot;
use App\Service\Billing\PlanAvailability;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripeEntitlement;
use App\Service\Billing\StripePriceMap;
use App\Service\Compute\ComputeArtefactStore;
use App\Service\Compute\ComputeClient;
use App\Service\Compute\ComputeConfig;
use App\Service\Compute\ComputeWorkspaceService;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Email\InternalEmailService;
use App\Service\Email\MailerConfig;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\LegacyLevelGrants;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\PolicyAllowList;
use App\Service\Iam\UserLifecycleService;
use App\Service\Multitask\Execution\Runner\CodeRunRunner;
use App\Service\Plugin\PluginManager;
use App\Service\Plugin\PluginManifest;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\UsageStatsService;
use App\Tests\Support\BillingSettingsDoubles;
use App\Tests\Support\MemoryLevelGrants;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Stripe\StripeObject;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * What each account level answers, everywhere the code asks about a level:
 * limits, roles, paid features, Stripe, sign-up codes and plans, group policy
 * tiers, what an administrator may assign, plugin activation, compute caps
 * and the plan name on the usage page.
 *
 * One row per level, lowest first, and one code that is not a level. Each
 * table below is the recorded answer. The seats EDU, CORE and PRO and the
 * plan they replaced, Legacy Pro (LPRO), were recorded when they were added. A change of the level lists must leave
 * every table as it is; a change that means to move an answer edits the
 * table in the same commit, so the review sees it.
 *
 * The default compute caps and the plan name are private methods and are
 * read by reflection. Everything else goes through the public API.
 */
final class AccountLevelCharacterizationTest extends TestCase
{
    use BillingSettingsDoubles;

    use MemoryLevelGrants;

    /** A code that is not an account level. */
    private const UNKNOWN = 'GOLD';

    /** @var list<string> */
    private const LEVELS = ['NEW', 'EDU', 'CORE', 'PRO', 'LPRO', 'TEAM', 'BUSINESS', 'ADMIN', self::UNKNOWN];

    /** One price per slot. The LPRO slot holds the price the Pro plan of before the seats was sold at. */
    private const PRICES = [
        'EDU' => 'price_test_edu',
        'CORE' => 'price_test_core',
        'PRO' => 'price_test_pro',
        'LPRO' => 'price_test_legacy',
        'TEAM' => 'price_test_team',
        'BUSINESS' => 'price_test_business',
    ];

    public function testTheLimitsLevelOfAnAccountWithoutASubscription(): void
    {
        self::assertSame(
            ['NEW' => 'NEW', 'EDU' => 'EDU', 'CORE' => 'CORE', 'PRO' => 'PRO', 'LPRO' => 'LPRO', 'TEAM' => 'TEAM', 'BUSINESS' => 'BUSINESS', 'ADMIN' => 'ADMIN', 'GOLD' => 'NEW'],
            $this->perLevel(fn (string $level): string => $this->user($level)->getRateLimitLevel()),
        );
        self::assertSame('ANONYMOUS', $this->user('ANONYMOUS')->getRateLimitLevel());
        self::assertSame('NEW', $this->user('pro')->getRateLimitLevel(), 'The stored code is compared as written');
    }

    public function testTheLimitsLevelOfAnAccountWithAnActiveSubscription(): void
    {
        $active = ['status' => 'active', 'subscription_end' => time() + 3600];

        self::assertSame(
            ['NEW' => 'NEW', 'EDU' => 'EDU', 'CORE' => 'CORE', 'PRO' => 'PRO', 'LPRO' => 'LPRO', 'TEAM' => 'TEAM', 'BUSINESS' => 'BUSINESS', 'ADMIN' => 'ADMIN', 'GOLD' => 'GOLD'],
            $this->perLevel(fn (string $level): string => $this->user($level, $active)->getRateLimitLevel()),
        );
    }

    public function testTheRolesOfAnAccount(): void
    {
        self::assertSame(
            [
                'NEW' => ['ROLE_USER'],
                'EDU' => ['ROLE_USER', 'ROLE_PRO'],
                'CORE' => ['ROLE_USER', 'ROLE_PRO'],
                'PRO' => ['ROLE_USER', 'ROLE_PRO'],
                'LPRO' => ['ROLE_USER', 'ROLE_PRO'],
                'TEAM' => ['ROLE_USER', 'ROLE_PRO'],
                'BUSINESS' => ['ROLE_USER', 'ROLE_PRO', 'ROLE_BUSINESS'],
                'ADMIN' => ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_PRO', 'ROLE_BUSINESS'],
                'GOLD' => ['ROLE_USER'],
            ],
            $this->perLevel(fn (string $level): array => array_values($this->user($level)->getRoles())),
        );
        self::assertSame(['ROLE_USER'], array_values($this->user('pro')->getRoles()));
    }

    public function testWhichLevelsHoldThePaidFeatures(): void
    {
        $billingOn = new PremiumFeatureGate(new BillingService('sk_live_test', new StripePriceMap(['PRO' => 'price_1RealPro'])));
        $billingOff = new PremiumFeatureGate(new BillingService('', new StripePriceMap([])));
        $paid = ['NEW' => false, 'EDU' => true, 'CORE' => true, 'PRO' => true, 'LPRO' => true, 'TEAM' => true, 'BUSINESS' => true, 'ADMIN' => true, 'GOLD' => false];

        self::assertSame($paid, $this->perLevel(static fn (string $level): bool => $billingOn->isPaidLevel($level)));
        self::assertSame($paid, $this->perLevel(static fn (string $level): bool => $billingOn->isUnlockedForLevel($level)));
        self::assertSame($paid, $this->perLevel(fn (string $level): bool => $billingOn->isUnlockedFor($this->user($level))));
        self::assertSame(
            array_fill_keys(self::LEVELS, true),
            $this->perLevel(static fn (string $level): bool => $billingOff->isUnlockedForLevel($level)),
        );
        self::assertTrue($billingOn->isPaidLevel('pro'), 'The gate upper-cases what it is asked');
        self::assertFalse($billingOn->isPaidLevel('ANONYMOUS'));
    }

    public function testWhichLevelAStripePriceGrants(): void
    {
        $granted = [];
        foreach (self::LEVELS as $level) {
            $entitlement = $this->entitlement();
            $price = self::PRICES[$level] ?? 'price_test_'.strtolower($level);
            $user = $this->user('NEW');
            $inForce = $entitlement->apply($user, $this->subscription('sub_'.$level, $price), $this->stripe(['status' => 'paid', 'paid' => true]));
            $granted[$level] = [$entitlement->levelForPrice($price), $inForce, $user->getUserLevel()];
        }

        self::assertSame(
            [
                'NEW' => ['NEW', false, 'NEW'],
                'EDU' => ['EDU', true, 'EDU'],
                'CORE' => ['CORE', true, 'CORE'],
                'PRO' => ['PRO', true, 'PRO'],
                'LPRO' => ['LPRO', true, 'LPRO'],
                'TEAM' => ['TEAM', true, 'TEAM'],
                'BUSINESS' => ['BUSINESS', true, 'BUSINESS'],
                'ADMIN' => ['NEW', false, 'NEW'],
                'GOLD' => ['NEW', false, 'NEW'],
            ],
            $granted,
        );
    }

    public function testTheHighestSettledStripeSubscriptionWins(): void
    {
        $entitlement = $this->entitlement();
        $paid = $this->stripe(['status' => 'paid', 'paid' => true]);
        $pro = $this->subscription('sub_pro', self::PRICES['PRO'], $paid);
        $team = $this->subscription('sub_team', self::PRICES['TEAM'], $paid);
        $business = $this->subscription('sub_business', self::PRICES['BUSINESS'], $paid);
        $edu = $this->subscription('sub_edu', self::PRICES['EDU'], $paid);
        $core = $this->subscription('sub_core', self::PRICES['CORE'], $paid);
        $legacy = $this->subscription('sub_legacy', self::PRICES['LPRO'], $paid);
        $unsold = $this->subscription('sub_unsold', 'price_test_unsold', $paid);

        self::assertSame('sub_business', $entitlement->highestSettled([$pro, $business, $team])[0]->id ?? null);
        self::assertSame('sub_team', $entitlement->highestSettled([$team, $pro])[0]->id ?? null);
        self::assertSame('sub_pro', $entitlement->highestSettled([$unsold, $pro])[0]->id ?? null);
        self::assertSame('sub_core', $entitlement->highestSettled([$edu, $core])[0]->id ?? null);
        self::assertSame('sub_pro', $entitlement->highestSettled([$pro, $core, $edu])[0]->id ?? null);
        self::assertSame('sub_legacy', $entitlement->highestSettled([$pro, $legacy])[0]->id ?? null, 'Legacy Pro ranks above the PRO seat');
        self::assertSame('sub_team', $entitlement->highestSettled([$legacy, $team])[0]->id ?? null);
        self::assertNull($entitlement->highestSettled([$unsold]));
    }

    public function testWhichLevelsASignupCodeMayCarry(): void
    {
        $refused = 'Unknown sign-up code level "%s"; expected one of NEW, EDU, CORE, PRO, TEAM, BUSINESS';

        self::assertSame(
            [
                'NEW' => 'accepted',
                'EDU' => 'accepted',
                'CORE' => 'accepted',
                'PRO' => 'accepted',
                // A new code cannot promise the plan that is no longer sold.
                'LPRO' => sprintf($refused, 'LPRO'),
                'TEAM' => 'accepted',
                'BUSINESS' => 'accepted',
                'ADMIN' => sprintf($refused, 'ADMIN'),
                'GOLD' => sprintf($refused, 'GOLD'),
            ],
            $this->perLevel(fn (string $level): string => $this->outcome(static fn () => (new SignupCode())->setLevel($level))),
        );
        self::assertSame(sprintf($refused, 'pro'), $this->outcome(static fn () => (new SignupCode())->setLevel('pro')));
    }

    public function testWhichPlansASignupMayChoose(): void
    {
        $registration = $this->createStub(RegistrationConfig::class);
        $registration->method('isAdmissionMode')->willReturn(true);
        $billing = $this->createStub(BillingService::class);
        $billing->method('isEnabled')->willReturn(true);
        $admission = new SignupAdmission(
            $registration,
            $this->createStub(SignupCodeRepository::class),
            $this->createStub(EntityManagerInterface::class),
            new PlanAvailability($billing, $this->createStub(SubscriptionRepository::class), new StripePriceMap(self::PRICES), $this->legacySlot(), $this->appOnlyPlans()),
            $this->levelGrants(),
        );

        $chosen = $this->perLevel(static function (string $level) use ($admission): string {
            try {
                return 'plan '.($admission->resolve($level, null)['plan'] ?? '');
            } catch (SignupBlockedException $e) {
                return $e->getReasonCode();
            }
        });

        self::assertSame(
            [
                'NEW' => 'SIGNUP_PLAN_INVALID',
                'EDU' => 'plan EDU',
                'CORE' => 'plan CORE',
                'PRO' => 'plan PRO',
                // Its price slot is filled, and it is still not for sale.
                'LPRO' => 'SIGNUP_PLAN_INVALID',
                'TEAM' => 'plan TEAM',
                'BUSINESS' => 'plan BUSINESS',
                'ADMIN' => 'SIGNUP_PLAN_INVALID',
                'GOLD' => 'SIGNUP_PLAN_INVALID',
            ],
            $chosen,
        );
    }

    public function testWhichTiersAGroupPolicyMaySet(): void
    {
        $policy = new GroupPolicyService(
            $this->createStub(LayeredConfigResolver::class),
            $this->createStub(GroupConfigRepository::class),
            $this->createStub(ConfigRepository::class),
            $this->createStub(ModelRepository::class),
            $this->createStub(AuditLogWriter::class),
        );
        $refused = 'Rate-limit tier must be NEW, EDU, CORE, PRO, LPRO, TEAM or BUSINESS.';

        self::assertSame(
            ['NEW' => 'accepted', 'EDU' => 'accepted', 'CORE' => 'accepted', 'PRO' => 'accepted', 'LPRO' => 'accepted', 'TEAM' => 'accepted', 'BUSINESS' => 'accepted', 'ADMIN' => $refused, 'GOLD' => $refused],
            $this->perLevel(fn (string $level): string => $this->outcome(static fn () => $policy->validateStoredValue('RATELIMITS', 'TIER', $level))),
        );
        self::assertSame('accepted', $this->outcome(static fn () => $policy->validateStoredValue('RATELIMITS', 'TIER', 'team')));
    }

    public function testTheTierAGroupPolicyGivesAFreeAccount(): void
    {
        $resolved = $this->perLevel(function (string $tier): string {
            $resolver = $this->createStub(LayeredConfigResolver::class);
            $resolver->method('resolve')->willReturn($tier);
            $limits = new RateLimitService(
                $this->createStub(ConfigRepository::class),
                $this->createStub(EntityManagerInterface::class),
                new NullLogger(),
                $this->createStub(PlanLimitEnforcement::class),
                $this->createStub(CostCalculationService::class),
                $this->createStub(CostBudgetCalculator::class),
                $resolver,
            );

            return $limits->resolveRateLimitLevel($this->user('NEW'));
        });

        self::assertSame(
            ['NEW' => 'NEW', 'EDU' => 'EDU', 'CORE' => 'CORE', 'PRO' => 'PRO', 'LPRO' => 'LPRO', 'TEAM' => 'TEAM', 'BUSINESS' => 'BUSINESS', 'ADMIN' => 'NEW', 'GOLD' => 'NEW'],
            $resolved,
        );
    }

    public function testTheHighestTierOfSeveralGroupsWins(): void
    {
        self::assertSame('BUSINESS', PolicyAllowList::merge('RATELIMITS', 'TIER', ['PRO', 'BUSINESS', 'TEAM']));
        self::assertSame('TEAM', PolicyAllowList::merge('RATELIMITS', 'TIER', ['team', 'NEW', 'PRO']));
        self::assertSame('PRO', PolicyAllowList::merge('RATELIMITS', 'TIER', ['ADMIN', 'PRO', self::UNKNOWN]));
        self::assertSame('CORE', PolicyAllowList::merge('RATELIMITS', 'TIER', ['EDU', 'CORE', 'NEW']));
        self::assertSame('LPRO', PolicyAllowList::merge('RATELIMITS', 'TIER', ['PRO', 'LPRO', 'EDU']));
        self::assertSame(self::UNKNOWN, PolicyAllowList::merge('RATELIMITS', 'TIER', [self::UNKNOWN, 'ADMIN']));
    }

    public function testWhichLevelsAnAdministratorMayGiveANewAccount(): void
    {
        $people = $this->people();
        $refused = 'level must be one of: NEW, EDU, CORE, PRO, LPRO, TEAM, BUSINESS';
        // The password is too short on purpose: a level that passes is stopped by the next check.
        $accepted = 'Password must be 8-64 characters and contain an uppercase letter, a lowercase letter, and a number';

        self::assertSame(
            ['NEW' => $accepted, 'EDU' => $accepted, 'CORE' => $accepted, 'PRO' => $accepted, 'LPRO' => $accepted, 'TEAM' => $accepted, 'BUSINESS' => $accepted, 'ADMIN' => $refused, 'GOLD' => $refused],
            $this->perLevel(fn (string $level): string => $this->outcome(
                fn () => $people->create($this->user('ADMIN'), 'ada@example.com', 'Ada', $level, 'short', '127.0.0.1'),
            )),
        );
    }

    public function testWhichLevelsAnAdministratorMaySetOnAnAccount(): void
    {
        $people = $this->people();

        self::assertSame(
            ['NEW' => 'accepted', 'EDU' => 'accepted', 'CORE' => 'accepted', 'PRO' => 'accepted', 'LPRO' => 'accepted', 'TEAM' => 'accepted', 'BUSINESS' => 'accepted', 'ADMIN' => 'accepted', 'GOLD' => 'Invalid level'],
            $this->perLevel(fn (string $level): string => $this->outcome(
                fn () => $people->changeLevel($this->user('ADMIN'), $this->user('NEW'), $level, '127.0.0.1'),
            )),
        );
    }

    public function testWhichLevelsAnIntegrationMayGiveAProvisionedAccount(): void
    {
        $provisioning = new AdminUserProvisioningService(
            $this->createStub(UserRepository::class),
            $this->createStub(ApiKeyRepository::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(UserLifecycleService::class),
            new NullLogger(),
            $this->createStub(ExternalIdentityRepository::class),
            new PremiumFeatureGate(new BillingService('', new StripePriceMap([]))),
        );
        $refused = 'level must be one of: NEW, EDU, CORE, PRO, LPRO, TEAM, BUSINESS';
        // The password is too short on purpose: a level that passes is stopped by the next check.
        $accepted = 'password must be at least 8 characters';

        self::assertSame(
            ['NEW' => $accepted, 'EDU' => $accepted, 'CORE' => $accepted, 'PRO' => $accepted, 'LPRO' => $accepted, 'TEAM' => $accepted, 'BUSINESS' => $accepted, 'ADMIN' => $refused, 'GOLD' => $refused],
            $this->perLevel(fn (string $level): string => $this->outcome(
                static fn () => $provisioning->provision('nextcloud', 'ext-1', 'ada@example.com', 'Ada', $level, 'short'),
            )),
        );
    }

    public function testTheLevelTheUserListShows(): void
    {
        $shown = static function (AdminPeopleAccountService $people, User $user): string {
            return (string) $people->listRows([$user], false, [], [])[0]['level'];
        };
        $people = $this->people();

        self::assertSame(
            ['NEW' => 'NEW', 'EDU' => 'EDU', 'CORE' => 'CORE', 'PRO' => 'PRO', 'LPRO' => 'LPRO', 'TEAM' => 'TEAM', 'BUSINESS' => 'BUSINESS', 'ADMIN' => 'ADMIN', 'GOLD' => 'NEW'],
            $this->perLevel(fn (string $level): string => $shown($people, $this->user($level))),
        );
        self::assertSame('ANONYMOUS', $shown($people, $this->user('ANONYMOUS')));
        self::assertSame('NEW', $shown($people, $this->user('pro')), 'The stored code is compared as written');
    }

    public function testWhichLevelsGetTheBundledPlugins(): void
    {
        /** @var \ArrayObject<int, mixed> $queries */
        $queries = new \ArrayObject();
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $_sql, array $params) use ($queries): array {
                $queries->append($params['levels'] ?? null);

                return [];
            },
        );
        $plugins = $this->createStub(PluginManager::class);
        $plugins->method('listAvailablePlugins')->willReturn([new PluginManifest('synaform', '4.4.3', 'Forms')]);
        $active = ['NEW' => true, 'EDU' => true, 'CORE' => true, 'PRO' => true, 'LPRO' => true, 'TEAM' => true, 'BUSINESS' => true, 'ADMIN' => true, 'GOLD' => false];

        (new BundledPluginSeeder($connection, $this->createStub(ConfigRepository::class), $plugins, new NullLogger()))->seed();

        $fromSeeder = count($queries);
        self::assertGreaterThan(0, $fromSeeder);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $application = new Application();
        $application->addCommand(new InstallPluginForVerifiedUsersCommand($em, $plugins));
        (new CommandTester($application->find('app:plugin:install-verified-users')))->execute(['pluginName' => 'synaform']);

        self::assertGreaterThan($fromSeeder, count($queries));
        // The seeder and the command each asked for the accounts of the same levels.
        foreach ($queries as $queried) {
            self::assertIsArray($queried);
            self::assertSame($active, $this->perLevel(static fn (string $level): bool => in_array($level, $queried, true)));
            self::assertNotContains('ANONYMOUS', $queried);
        }
    }

    public function testTheDefaultComputeCaps(): void
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('resolveRateLimitLevel')->willReturnCallback(static fn (User $user): string => $user->getUserLevel());
        $config = new ComputeConfig($this->createStub(ConfigRepository::class), 'http://compute:8080', 'token-token-token-token-token-32b');
        $workspaces = new ComputeWorkspaceService(
            $config,
            $this->createStub(ComputeClient::class),
            $this->createStub(ComputeWorkspaceRepository::class),
            $limits,
            new LockFactory(new InMemoryStore()),
        );
        $runner = new CodeRunRunner(
            $config,
            $this->createStub(ComputeClient::class),
            $this->createStub(ComputeArtefactStore::class),
            $this->createStub(ComputeRunRepository::class),
            $this->createStub(FileRepository::class),
            $this->createStub(UserRepository::class),
            $limits,
            new NullLogger(),
            '/tmp',
        );
        $caps = fn (string $level): array => [
            'workspace MB' => $this->callPrivate($workspaces, 'defaultQuotaMb', $this->user($level)),
            'concurrent runs' => $this->callPrivate($runner, 'defaultConcurrentCap', $this->user($level)),
            'CPU seconds a day' => $this->callPrivate($runner, 'defaultCpuCap', $this->user($level)),
        ];

        self::assertSame(
            [
                'NEW' => ['workspace MB' => 256, 'concurrent runs' => 1, 'CPU seconds a day' => 60],
                // The seats and Legacy Pro get the caps the Pro plan had.
                'EDU' => ['workspace MB' => 512, 'concurrent runs' => 2, 'CPU seconds a day' => 300],
                'CORE' => ['workspace MB' => 512, 'concurrent runs' => 2, 'CPU seconds a day' => 300],
                'PRO' => ['workspace MB' => 512, 'concurrent runs' => 2, 'CPU seconds a day' => 300],
                'LPRO' => ['workspace MB' => 512, 'concurrent runs' => 2, 'CPU seconds a day' => 300],
                'TEAM' => ['workspace MB' => 1024, 'concurrent runs' => 4, 'CPU seconds a day' => 900],
                'BUSINESS' => ['workspace MB' => 2048, 'concurrent runs' => 4, 'CPU seconds a day' => 3600],
                'ADMIN' => ['workspace MB' => 2048, 'concurrent runs' => 4, 'CPU seconds a day' => 3600],
                'GOLD' => ['workspace MB' => 256, 'concurrent runs' => 1, 'CPU seconds a day' => 60],
            ],
            $this->perLevel($caps),
        );
        self::assertSame(['workspace MB' => 0, 'concurrent runs' => 1, 'CPU seconds a day' => 0], $caps('ANONYMOUS'));
        self::assertSame(['workspace MB' => 512, 'concurrent runs' => 2, 'CPU seconds a day' => 300], $caps('pro'), 'The caps upper-case the level');
    }

    public function testThePlanNameOnTheUsagePage(): void
    {
        $stats = new UsageStatsService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(ConfigRepository::class),
            $this->createStub(RateLimitService::class),
            new NullLogger(),
        );

        self::assertSame(
            [
                'NEW' => 'Free Plan',
                'EDU' => 'EDU Plan',
                'CORE' => 'CORE Plan',
                'PRO' => 'PRO Plan',
                'LPRO' => 'Legacy Pro Plan',
                'TEAM' => 'Team Plan',
                'BUSINESS' => 'Business Plan',
                'ADMIN' => 'Unknown',
                'GOLD' => 'Unknown',
            ],
            $this->perLevel(fn (string $level): string => $this->callPrivate($stats, 'getPlanName', $level)),
        );
        self::assertSame('Anonymous (Not Verified)', $this->callPrivate($stats, 'getPlanName', 'ANONYMOUS'));
        self::assertSame('Unknown', $this->callPrivate($stats, 'getPlanName', 'pro'), 'The level is compared as written');
    }

    public function testTheGrantsAnOlderAccountIsGivenFromALiveStripeRecord(): void
    {
        $planner = new LegacyLevelGrants($this->createStub(AuditLogEntryRepository::class), 'admin');
        $live = ['source' => 'stripe', 'status' => 'active', 'stripe_subscription_id' => 'sub_1'];
        $levels = static fn (array $bySource): array => array_map(static fn (array $grant): string => $grant['level'], $bySource);

        self::assertSame(
            [
                'NEW' => [],
                'EDU' => ['stripe' => 'EDU'],
                'CORE' => ['stripe' => 'CORE'],
                'PRO' => ['stripe' => 'PRO'],
                'LPRO' => ['stripe' => 'LPRO'],
                'TEAM' => ['stripe' => 'TEAM'],
                'BUSINESS' => ['stripe' => 'BUSINESS'],
                'ADMIN' => ['bootstrap' => 'ADMIN'],
                'GOLD' => [],
            ],
            $this->perLevel(fn (string $level): array => $levels($planner->plan($this->user($level, $live), false)->bySource())),
            'A record that names no plan owns the paid level of the account',
        );
        self::assertSame(
            [
                'NEW' => [],
                'EDU' => ['stripe' => 'EDU'],
                'CORE' => ['stripe' => 'CORE'],
                'PRO' => ['stripe' => 'PRO'],
                'LPRO' => ['stripe' => 'LPRO'],
                'TEAM' => ['stripe' => 'TEAM'],
                'BUSINESS' => ['stripe' => 'BUSINESS'],
                'ADMIN' => [],
                'GOLD' => [],
            ],
            $this->perLevel(fn (string $plan): array => $levels($planner->plan($this->user('NEW', $live + ['plan' => $plan]), false)->bySource())),
            'A record that names a plan owns that plan when it is a paid level',
        );
    }

    /**
     * @template T
     *
     * @param callable(string): T $answer
     *
     * @return array<string, T>
     */
    private function perLevel(callable $answer): array
    {
        $answers = [];
        foreach (self::LEVELS as $level) {
            $answers[$level] = $answer($level);
        }

        return $answers;
    }

    /**
     * "accepted" when the call returns, the message of the exception when it throws.
     */
    private function outcome(callable $call): string
    {
        try {
            $call();
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return 'accepted';
    }

    /**
     * @param array<string, mixed> $subscription
     */
    private function user(string $level, array $subscription = []): User
    {
        $user = new User();
        $user->setMail('level@test.synaplan.com');
        $user->setUserLevel($level);
        $user->setCreated(date('Y-m-d H:i:s'));
        $user->setPaymentDetails([] === $subscription ? [] : ['subscription' => $subscription]);

        return $user;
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

    private function entitlement(): StripeEntitlement
    {
        return new StripeEntitlement(
            $this->createStub(SignupAnomalyAlert::class),
            new NullLogger(),
            new StripePriceMap(self::PRICES),
            $this->levelGrants(),
            $this->legacySlot(),
        );
    }

    /** The slot of Legacy Pro on an install where nobody pays for Legacy Pro through Stripe. */
    private function legacySlot(): LegacyPriceSlot
    {
        return new LegacyPriceSlot(new StripePriceMap(self::PRICES), $this->createStub(UserLevelGrantRepository::class));
    }

    private function subscription(string $id, string $price, ?StripeObject $latestInvoice = null): StripeObject
    {
        return $this->stripe([
            'id' => $id,
            'status' => 'active',
            'latest_invoice' => $latestInvoice,
            'items' => $this->stripe(['data' => [
                $this->stripe(['price' => $this->stripe(['id' => $price]), 'current_period_start' => 1, 'current_period_end' => 2]),
            ]]),
        ]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function stripe(array $values): StripeObject
    {
        return StripeObject::constructFrom($values);
    }

    private function callPrivate(object $service, string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($service, $method))->invoke($service, ...$arguments);
    }
}
