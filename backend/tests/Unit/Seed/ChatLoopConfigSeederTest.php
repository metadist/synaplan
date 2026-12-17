<?php

declare(strict_types=1);

namespace App\Tests\Unit\Seed;

use App\Seed\ChatLoopConfigSeeder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class ChatLoopConfigSeederTest extends TestCase
{
    public function testItSeedsTheLoopOnAndOnlyWhereTheRowIsMissing(): void
    {
        $seen = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params) use (&$seen): int {
                $seen[] = [$sql, $params];

                return 1;
            }
        );

        $result = (new ChatLoopConfigSeeder($connection))->seed();

        self::assertCount(1, $seen);
        self::assertStringStartsWith('INSERT IGNORE INTO BCONFIG', $seen[0][0]);
        self::assertSame([0, 'LOOP', 'ENABLED', '1'], $seen[0][1]);
        self::assertSame(1, $result->inserted);
    }

    public function testAStoredRowIsCountedAsSkipped(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturn(0);

        $result = (new ChatLoopConfigSeeder($connection))->seed();

        self::assertSame(0, $result->inserted);
        self::assertSame(1, $result->skipped);
    }
}
