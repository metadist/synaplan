<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Billing settings live in BCONFIG group `BILLING` and are read in one place,
 * `Service/Billing/BillingSettings`, from the list `BillingSetting`. That is
 * what makes every one of them settable from the environment and puts every
 * one into the documentation table.
 *
 * Two readers are older than the list and stay: the markup in
 * `RateLimitService` and the pay-first switch. A third class that names the
 * group fails this test. Add the setting to `BillingSetting` and read it
 * through `BillingSettings` instead.
 */
final class BillingGroupReadersTest extends TestCase
{
    /** Each way of naming the group, and the files under src/ that may use it. */
    private const ALLOWED = [
        '/[\'"]BILLING[\'"]/' => [
            // The list of groups that can be pinned from the environment.
            'Model/ConfigEnvOverride.php',
            'Service/Billing/BillingSetting.php',
            'Service/Billing/PayFirst/PayFirstConfig.php',
            'Service/RateLimitService.php',
        ],
        '/BillingSetting::GROUP\b/' => [
            'Service/Billing/BillingSettings.php',
        ],
        '/\bMARKUP_CONFIG_GROUP\b/' => [
            'Service/RateLimitService.php',
        ],
        '/PayFirstConfig::CONFIG_GROUP\b/' => [],
    ];

    public function testOnlyTheKnownReadersNameTheBillingGroup(): void
    {
        $root = dirname(__DIR__, 2).'/src';
        $hits = [];
        $seen = array_fill_keys(array_keys(self::ALLOWED), false);

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        // Read every PHP file once and test it against each way of naming the group.
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            $relative = substr($file->getPathname(), strlen($root) + 1);

            foreach (self::ALLOWED as $pattern => $allowed) {
                if (1 !== preg_match($pattern, $contents)) {
                    continue;
                }
                $seen[$pattern] = true;
                if (!in_array($relative, $allowed, true)) {
                    $hits[] = $relative.' names the billing group ('.$pattern.')';
                }
            }
        }

        self::assertSame([], $hits);
        // A pattern that matches nothing any more would guard nothing.
        self::assertTrue($seen['/[\'"]BILLING[\'"]/'], 'The scan found no file that names the group; the pattern is stale.');
    }
}
