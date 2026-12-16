<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\PlatformLink;

use App\Entity\CloudWatch;
use App\Service\PlatformLink\PickupScope;
use PHPUnit\Framework\TestCase;

final class PickupScopeTest extends TestCase
{
    public function testAWatchedFolderMayBeReadButNothingAroundIt(): void
    {
        $watched = ['mode' => 'watched', 'folders' => []];
        $watches = [self::watch(CloudWatch::KIND_FOLDER, '41', 'Invoices/2026'), self::watch(CloudWatch::KIND_FILE, '42', 'Private/salaries.txt')];

        self::assertSame(
            [true, true, true, false, false, false, false],
            [
                PickupScope::allows($watched, ['folder_path' => 'Invoices/2026'], $watches),
                PickupScope::allows($watched, ['folder_path' => '/Invoices/2026/'], $watches),
                PickupScope::allows($watched, ['folder_id' => '41'], $watches),
                PickupScope::allows($watched, ['folder_path' => 'Invoices'], $watches),
                PickupScope::allows($watched, ['folder_path' => 'Invoices/2026/Q1'], $watches),
                PickupScope::allows($watched, ['folder_path' => 'Private/salaries.txt'], $watches),
                PickupScope::allows($watched, ['folder_path' => 'Invoices/2026'], []),
            ],
        );
    }

    public function testAStoppedWatchNoLongerOpensItsFolder(): void
    {
        $watch = self::watch(CloudWatch::KIND_FOLDER, '41', 'Invoices/2026');
        $watch->mark(CloudWatch::STATE_STOPPED, CloudWatch::REASON_BY_OWNER);

        self::assertFalse(PickupScope::allows(['mode' => 'watched', 'folders' => []], ['folder_path' => 'Invoices/2026'], [$watch]));
    }

    public function testTheModesReadWhatThePersonChose(): void
    {
        $allowed = ['mode' => 'allowed', 'folders' => [['id' => '12', 'path' => 'Docs']]];
        $watches = [self::watch(CloudWatch::KIND_FOLDER, '41', 'Invoices/2026')];

        self::assertSame(
            [true, true, true, false],
            [
                PickupScope::allows(['mode' => 'all', 'folders' => []], ['folder_path' => 'Private'], []),
                PickupScope::allows($allowed, ['folder_path' => 'Docs'], $watches),
                PickupScope::allows($allowed, ['folder_path' => 'Invoices/2026'], $watches),
                PickupScope::allows($allowed, ['folder_path' => 'Private'], $watches),
            ],
        );
    }

    private static function watch(string $kind, string $id, string $path): CloudWatch
    {
        return (new CloudWatch(7, $kind, $id))->setTargetPath($path);
    }
}
