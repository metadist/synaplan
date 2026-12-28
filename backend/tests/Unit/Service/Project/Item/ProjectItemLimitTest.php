<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Item;

use App\Repository\ConfigRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectItemLimit;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsConfig;
use PHPUnit\Framework\TestCase;

/**
 * The operator's own limit of items in one project (§0 #219): there is none
 * unless one is set, and then nothing is counted either.
 */
final class ProjectItemLimitTest extends TestCase
{
    public function testWithoutALimitThereIsAlwaysRoomAndNothingIsCounted(): void
    {
        $items = $this->createMock(ProjectItemRepository::class);
        $items->expects(self::never())->method('countOnBoard');
        $limit = new ProjectItemLimit($items, $this->config(null));

        $limit->assertRoom(7, 5000);
        $room = $limit->room(7);

        self::assertTrue($room->takes(100_000));
        $room->fill();
        $room->free();
        self::assertTrue($room->takes(100_000));
    }

    public function testTheLimitOfTheOperatorHoldsWhileItemsAreWrittenInARow(): void
    {
        $room = $this->limit(max: 10, onBoard: 8)->room(7);

        self::assertTrue($room->takes(2));
        self::assertFalse($room->takes(3));
        $room->fill();
        $room->fill();
        self::assertFalse($room->takes());
        $room->free();
        self::assertTrue($room->takes());
    }

    public function testAProjectAboveALimitSetLaterTakesNothingUntilThereIsRoom(): void
    {
        $limit = $this->limit(max: 10, onBoard: 12);

        $room = $limit->room(7);
        $room->free();
        $room->free();
        self::assertFalse($room->takes(), 'two items made way, and the project is only down to its limit');
        $room->free();
        self::assertTrue($room->takes());
    }

    public function testWhatFitsIsTakenAndOneMoreIsRefusedWithTheLimit(): void
    {
        $limit = $this->limit(max: 10, onBoard: 8);
        $limit->assertRoom(7, 2);

        $this->expectException(ProjectException::class);
        $this->expectExceptionMessage('10');
        $limit->assertRoom(7, 3);
    }

    private function limit(int $max, int $onBoard): ProjectItemLimit
    {
        $items = $this->createStub(ProjectItemRepository::class);
        $items->method('countOnBoard')->willReturn($onBoard);

        return new ProjectItemLimit($items, $this->config((string) $max));
    }

    private function config(?string $maxItems): ProjectsConfig
    {
        $rows = $this->createStub(ConfigRepository::class);
        $rows->method('getValue')->willReturnCallback(static fn (int $owner, string $group, string $setting): ?string => 'MAX_ITEMS' === $setting ? $maxItems : null);

        return new ProjectsConfig($rows);
    }
}
