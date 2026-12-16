<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam\Policy;

use App\Entity\Model;
use App\Repository\ConfigRepository;
use App\Repository\GroupConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatModelPolicy;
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
     * @param list<string> $allowed the catalog keys of the group allow-list; empty is no list
     */
    private function service(array $allowed = [], ?SeatModelPolicy $policy = null): GroupPolicyService
    {
        $resolver = $this->createStub(LayeredConfigResolver::class);
        $resolver->method('allowedCatalogKeys')->willReturn($allowed);

        $models = [];
        foreach (self::ROWS as $id => [$providerId, $service]) {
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
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        $rows = [];
        foreach (self::ROWS as $id => [$providerId, $service]) {
            $rows[] = ['id' => $id, 'service' => $service, 'providerId' => $providerId, 'name' => 'Seat rule '.$providerId, 'tag' => 'CHAT'];
        }

        return $rows;
    }
}
