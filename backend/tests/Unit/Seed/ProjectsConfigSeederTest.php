<?php

declare(strict_types=1);

namespace App\Tests\Unit\Seed;

use App\Seed\ProjectsConfigSeeder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class ProjectsConfigSeederTest extends TestCase
{
    public function testItSeedsProjectsAndMailFilesOnAndOnlyWhereARowIsMissing(): void
    {
        $seen = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params) use (&$seen): int {
                $seen[] = [$sql, $params];

                return 1;
            }
        );

        $result = (new ProjectsConfigSeeder($connection))->seed();

        self::assertCount(2, $seen);
        self::assertStringStartsWith('INSERT IGNORE INTO BCONFIG', $seen[0][0]);
        self::assertSame([0, 'PROJECTS', 'ENABLED', '1'], $seen[0][1]);
        self::assertSame([0, 'FILES', 'MAIL_ENABLED', '1'], $seen[1][1]);
        self::assertSame(2, $result->inserted);
    }

    public function testStoredRowsAreCountedAsSkipped(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturn(0);

        $result = (new ProjectsConfigSeeder($connection))->seed();

        self::assertSame(0, $result->inserted);
        self::assertSame(2, $result->skipped);
    }
}
