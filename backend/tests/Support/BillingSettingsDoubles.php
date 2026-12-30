<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Service\Billing\AppOnlyPlans;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\BillingSettings;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The real billing settings reader over a fixed environment and fixed
 * stored rows, for tests of the settings and of the code that reads them.
 */
trait BillingSettingsDoubles
{
    /**
     * @param array<string, string> $env    variable name → text
     * @param array<string, string> $stored BCONFIG setting name → text, group BILLING, owner 0
     */
    private function billingSettings(array $env = [], array $stored = [], ?LoggerInterface $logger = null): BillingSettings
    {
        $override = new ConfigEnvOverride($env);

        $repository = $this->createStub(ConfigRepository::class);
        // The real pin logic decides, so a group that cannot be pinned fails these tests.
        $repository->method('pinned')->willReturnCallback(
            static fn (string $group, string $setting): ?string => $override->forced($group, $setting)
        );
        // The reader asks for the rows as they are stored now, as text.
        $repository->method('ownValues')->willReturnCallback(
            static fn (int $ownerId, string $group): array => 0 === $ownerId && BillingSetting::GROUP === $group ? $stored : []
        );

        return new BillingSettings($repository, $logger ?? new NullLogger());
    }

    /** The plans kept for the mobile app, as the variable names them. None by default. */
    private function appOnlyPlans(string $pinned = ''): AppOnlyPlans
    {
        return new AppOnlyPlans($this->billingSettings([BillingSetting::APP_ONLY_PLANS->envVar() => $pinned]));
    }
}
