<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam\Policy;

use App\Entity\Model;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\GroupConfigRepository;
use App\Repository\ModelRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\UserLevelGrantRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\LegacyPriceSlot;
use App\Service\Billing\PlanAvailability;
use App\Service\Billing\SeatModelPolicy;
use App\Service\Billing\StripePriceMap;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\TestCase;

/**
 * What the picker shows locked: the chat rows the seat of an account leaves
 * out, each with the lowest plan on sale that includes it. A row that no
 * plan on sale includes, or that the group allow-list leaves out, is not
 * shown, because moving up would not open it.
 *
 * The caller may buy other plans than the ones on sale through Stripe: the
 * app sells the store's plans, and nothing to an account Stripe bills. A
 * row then names the lowest plan the caller can buy, and is not
 * purchasable when the caller can buy none that includes it.
 */
final class GroupPolicySeatLockedRowsTest extends TestCase
{
    use SeatModelDoubles;

    private const EDU_ACCOUNT = 7;
    private const CORE_ACCOUNT = 8;
    private const PRO_ACCOUNT = 9;
    private const TEAM_ACCOUNT = 10;

    private const LEVELS = [
        self::EDU_ACCOUNT => 'EDU',
        self::CORE_ACCOUNT => 'CORE',
        self::PRO_ACCOUNT => 'PRO',
        self::TEAM_ACCOUNT => 'TEAM',
    ];

    /** Row id → the model it lists, as the picker rows of one capability. */
    private const ROWS = [
        1 => [self::EDU_MODEL, self::LAB],
        2 => [self::CORE_MODEL, self::LAB],
        3 => [self::PRO_MODEL, self::LAB],
        4 => [self::NO_PLAN_MODEL, self::LAB],
        5 => ['open-model', self::OPEN_SERVICE],
    ];

    public function testAnEduSeatSeesWhatEachHigherPlanAdds(): void
    {
        $locked = $this->lockedFor(self::EDU_ACCOUNT, $this->service());

        self::assertSame([self::CORE_MODEL => 'CORE', self::PRO_MODEL => 'PRO'], $locked);
    }

    public function testACoreSeatSeesOnlyTheProModel(): void
    {
        self::assertSame([self::PRO_MODEL => 'PRO'], $this->lockedFor(self::CORE_ACCOUNT, $this->service()));
    }

    public function testTheHighestSeatAndALevelThatIsNoSeatSeeNothingLocked(): void
    {
        $service = $this->service();

        self::assertSame([], $this->lockedFor(self::PRO_ACCOUNT, $service), 'a model offered to no plan is not shown locked');
        self::assertSame([], $this->lockedFor(self::TEAM_ACCOUNT, $service));
        self::assertSame([], $this->lockedFor(null, $service), 'a caller without an account');
    }

    public function testAModelThatOnlyAPlanNotOnSaleIncludesIsLeftOut(): void
    {
        $service = $this->service(policy: $this->seatModelPolicy(levels: self::LEVELS, forSale: ['EDU', 'CORE']));

        self::assertSame([self::CORE_MODEL => 'CORE'], $this->lockedFor(self::EDU_ACCOUNT, $service));
    }

    public function testAModelNoSeatIsOfferedNamesAPlanThatIsNoSeatWhenThatPlanIsOnSale(): void
    {
        // Team is no seat and reaches every model, as the refusal of the API says too.
        $service = $this->service(policy: $this->seatModelPolicy(levels: self::LEVELS, forSale: ['EDU', 'CORE', 'PRO', 'TEAM']));

        self::assertSame([self::NO_PLAN_MODEL => 'Team'], $this->lockedFor(self::PRO_ACCOUNT, $service));
    }

    public function testAModelTheGroupAllowListLeavesOutIsLeftOut(): void
    {
        $service = $this->service(allowed: [self::LAB.':'.self::EDU_MODEL.':chat', self::LAB.':'.self::CORE_MODEL.':chat']);

        self::assertSame([self::CORE_MODEL => 'CORE'], $this->lockedFor(self::EDU_ACCOUNT, $service));
    }

    public function testWithTheRuleOffNothingIsLocked(): void
    {
        $policy = $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'], levels: self::LEVELS, forSale: ['EDU', 'CORE', 'PRO']);

        self::assertSame([], $this->lockedFor(self::EDU_ACCOUNT, $this->service(policy: $policy)));
    }

    public function testThePlansOnSaleAreReadOnceForTheWholeList(): void
    {
        $levels = ['EDU', 'CORE', 'PRO'];
        // Made-up price ids, one per plan on sale.
        $prices = new StripePriceMap(array_combine($levels, ['price_1TestSuiteEdu', 'price_1TestSuiteCore', 'price_1TestSuitePro']));
        $subscriptions = $this->createMock(SubscriptionRepository::class);
        $subscriptions->expects(self::exactly(count($levels)))->method('findByLevelAnyState')->willReturn(null);
        $plans = new PlanAvailability(
            new BillingService('sk_test_suite', $prices),
            $subscriptions,
            $prices,
            new LegacyPriceSlot($prices, $this->createStub(UserLevelGrantRepository::class)),
            $this->appOnlyPlans(),
        );
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(static fn (mixed $id): ?User => isset(self::LEVELS[$id]) ? self::accountOn(self::LEVELS[$id]) : null);

        $rows = [];
        for ($id = 1; $id <= 12; ++$id) {
            $rows[$id] = ['pro-only-'.$id, self::LAB];
        }
        $service = $this->service(policy: new SeatModelPolicy($this->seatModelRules(), $users, $plans), rows: $rows);

        self::assertCount(12, $service->seatLockedRows(self::EDU_ACCOUNT, $this->rows($rows), 'CHAT'));
    }

    public function testEveryRowIsPurchasableWhenTheCallerBuysThePlansOnSale(): void
    {
        self::assertSame([
            self::CORE_MODEL => ['CORE', true],
            self::PRO_MODEL => ['PRO', true],
        ], $this->entriesFor(self::EDU_ACCOUNT, null));
    }

    public function testARowNamesTheLowestPlanTheCallerCanBuy(): void
    {
        // The app: the store sells Legacy Pro, Team and Business, no seat.
        $inTheApp = static fn (): array => ['LPRO', 'TEAM', 'BUSINESS'];

        self::assertSame([
            self::CORE_MODEL => ['Legacy Pro', true],
            self::PRO_MODEL => ['Legacy Pro', true],
            // Legacy Pro is no seat and reaches every model, the one offered to no seat too.
            self::NO_PLAN_MODEL => ['Legacy Pro', true],
        ], $this->entriesFor(self::EDU_ACCOUNT, $inTheApp));
    }

    public function testARowNoPlanOfTheCallerIncludesNamesThePlanOnSaleAndIsNotPurchasable(): void
    {
        // The app offers nothing to an account that Stripe bills.
        self::assertSame([
            self::CORE_MODEL => ['CORE', false],
            self::PRO_MODEL => ['PRO', false],
        ], $this->entriesFor(self::EDU_ACCOUNT, static fn (): array => []));

        // A caller that buys only CORE: the PRO model is on sale, not to this caller.
        self::assertSame([
            self::CORE_MODEL => ['CORE', true],
            self::PRO_MODEL => ['PRO', false],
        ], $this->entriesFor(self::EDU_ACCOUNT, static fn (): array => ['CORE']));
    }

    public function testARowThatOnlyAPlanOfTheCallerIncludesIsShown(): void
    {
        // Stripe sells EDU only; the app sells Legacy Pro, which reaches every model.
        $policy = $this->seatModelPolicy(levels: self::LEVELS, forSale: ['EDU']);
        $service = $this->service(policy: $policy);

        self::assertSame([
            self::CORE_MODEL => ['Legacy Pro', true],
            self::PRO_MODEL => ['Legacy Pro', true],
            self::NO_PLAN_MODEL => ['Legacy Pro', true],
        ], $this->entriesFor(self::EDU_ACCOUNT, static fn (): array => ['LPRO'], $service));
        self::assertSame([], $this->entriesFor(self::EDU_ACCOUNT, static fn (): array => [], $service), 'neither the caller nor Stripe sells a plan that opens them');
    }

    public function testThePlansOfTheCallerAreReadOnceAndOnlyWhenARowIsLocked(): void
    {
        $reads = 0;
        $plansToBuy = static function () use (&$reads): array {
            ++$reads;

            return ['EDU', 'CORE', 'PRO'];
        };
        $service = $this->service();

        $service->seatLockedRows(self::EDU_ACCOUNT, $this->rows(), 'CHAT', $plansToBuy);
        self::assertSame(1, $reads, 'three refused rows, one read');

        $service->seatLockedRows(self::TEAM_ACCOUNT, $this->rows(), 'CHAT', $plansToBuy);
        self::assertSame(1, $reads, 'a level that is no seat reaches every row: nothing read');
    }

    public function testTheListTheSeatReachesIsUnchanged(): void
    {
        $rows = $this->service()->filterModelsByAllowList(self::EDU_ACCOUNT, $this->rows(), 'CHAT');

        self::assertSame([self::EDU_MODEL, 'open-model'], array_column($rows, 'providerId'));
    }

    /**
     * @return array<string, string> provider id → the plan the row names
     */
    private function lockedFor(?int $userId, GroupPolicyService $service): array
    {
        $locked = [];
        foreach ($service->seatLockedRows($userId, $this->rows(), 'CHAT') as $entry) {
            $locked[(string) $entry['row']['providerId']] = $entry['availableOn'];
        }

        return $locked;
    }

    /**
     * @param (\Closure(): list<string>)|null $plansToBuy
     *
     * @return array<string, array{string, bool}> provider id → the plan the row names, and whether the caller can buy it
     */
    private function entriesFor(int $userId, ?\Closure $plansToBuy, ?GroupPolicyService $service = null): array
    {
        $entries = [];
        foreach (($service ?? $this->service())->seatLockedRows($userId, $this->rows(), 'CHAT', $plansToBuy) as $entry) {
            $entries[(string) $entry['row']['providerId']] = [$entry['availableOn'], $entry['purchasable']];
        }

        return $entries;
    }

    /**
     * @param list<string>                      $allowed the catalog keys of the group allow-list; empty is no list
     * @param array<int, array{string, string}> $rows    row id → provider id and service
     */
    private function service(array $allowed = [], ?SeatModelPolicy $policy = null, array $rows = self::ROWS): GroupPolicyService
    {
        $resolver = $this->createStub(LayeredConfigResolver::class);
        $resolver->method('allowedCatalogKeys')->willReturn($allowed);

        $models = [];
        foreach ($rows as $id => [$providerId, $service]) {
            $models[$id] = self::modelRow($providerId, 'chat', $service);
        }
        $repository = $this->createStub(ModelRepository::class);
        $repository->method('find')->willReturnCallback(static fn (mixed $id): ?Model => $models[$id] ?? null);

        return new GroupPolicyService(
            $resolver,
            $this->createStub(GroupConfigRepository::class),
            $this->createStub(ConfigRepository::class),
            $repository,
            $this->createStub(AuditLogWriter::class),
            // The seats are on sale, Team and Business are not.
            $policy ?? $this->seatModelPolicy(levels: self::LEVELS, forSale: ['EDU', 'CORE', 'PRO']),
        );
    }

    /**
     * The rows as the picker lists them.
     *
     * @param array<int, array{string, string}> $models row id → provider id and service
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $models = self::ROWS): array
    {
        $rows = [];
        foreach ($models as $id => [$providerId, $service]) {
            $rows[] = ['id' => $id, 'service' => $service, 'providerId' => $providerId, 'name' => 'Seat rule '.$providerId, 'tag' => 'CHAT'];
        }

        return $rows;
    }
}
