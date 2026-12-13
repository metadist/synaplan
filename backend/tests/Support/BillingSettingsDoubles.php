<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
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
        $repository->method('findByOwnerGroupAndSetting')->willReturnCallback(
            static function (int $ownerId, string $group, string $setting) use ($stored): ?Config {
                if (0 !== $ownerId || BillingSetting::GROUP !== $group || !isset($stored[$setting])) {
                    return null;
                }

                return (new Config())->setOwnerId(0)->setGroup($group)->setSetting($setting)->setValue($stored[$setting]);
            }
        );

        return new BillingSettings($repository, $logger ?? new NullLogger());
    }
}
