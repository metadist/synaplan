<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Model\CreditPeriodTotals;
use App\Model\ReloadTotals;
use App\Repository\AuditLogEntryRepository;
use App\Repository\BillingReloadRepository;
use App\Repository\ConfigRepository;
use App\Repository\CreditPeriodRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Repository\UseLogRepository;
use App\Repository\UserLevelGrantRepository;
use App\Service\Billing\BillingMonth;
use App\Service\Billing\BillingSettings;
use App\Service\Billing\CostBudgetCalculator;
use App\Service\Billing\CreditLedger;
use App\Service\Billing\Reload\ReloadLimits;
use App\Service\Billing\Reload\ReloadSettings;
use App\Service\Iam\LegacyLevelGrants;
use App\Service\Iam\LevelGrantService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;

/**
 * The real budget calculator over a test's own plan and top-up doubles.
 *
 * For tests that build {@see \App\Service\RateLimitService} by hand. Unless a
 * test says otherwise the account has no reload and no closed month, and the
 * reload switches stand at their defaults.
 */
trait CostBudgetDoubles
{
    /**
     * @param float             $rawCost the provider cost BUSELOG holds for the account in any span
     * @param ReloadTotals|null $reloads what the account's reloads add up to; none when null
     */
    private function costBudgetCalculator(
        SubscriptionRepository $subscriptions,
        TopupRepository $topups,
        float $rawCost = 0.0,
        ?ReloadTotals $reloads = null,
        ?ClockInterface $clock = null,
    ): CostBudgetCalculator {
        $reloads ??= new ReloadTotals('0.00', null, null);

        $useLog = $this->createStub(UseLogRepository::class);
        $useLog->method('getTotalCostByUser')->willReturn($rawCost);

        $reloadRows = $this->createStub(BillingReloadRepository::class);
        $reloadRows->method('totalsFor')->willReturn($reloads);
        $reloadRows->method('paidUntil')->willReturn($reloads->paid);

        $periods = $this->createStub(CreditPeriodRepository::class);
        $periods->method('totalsFor')->willReturn(new CreditPeriodTotals('0.000000', null));
        $periods->method('close')->willReturn(false);

        $month = new BillingMonth();
        $limits = new ReloadLimits(new BillingSettings($this->createStub(ConfigRepository::class), new NullLogger()), new NullLogger());

        return new CostBudgetCalculator(
            $subscriptions,
            $topups,
            $useLog,
            new CreditLedger(
                $reloadRows,
                $periods,
                $useLog,
                $topups,
                $month,
                $subscriptions,
                new LevelGrantService(
                    $this->createStub(EntityManagerInterface::class),
                    $this->createStub(UserLevelGrantRepository::class),
                    new LegacyLevelGrants($this->createStub(AuditLogEntryRepository::class)),
                ),
                new NullLogger(),
            ),
            $month,
            new ReloadSettings($limits),
            $clock ?? new Clock(),
        );
    }
}
