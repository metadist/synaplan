<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Project\ProjectMemoryWall;
use PHPUnit\Framework\TestCase;

/**
 * Project memory walls for tests that build a turn by hand.
 */
final class ProjectWallStub
{
    /** A wall for plain chats: it holds nothing. */
    public static function open(): ProjectMemoryWall
    {
        return self::wall(false);
    }

    /** A wall for a project chat: it holds every message. */
    public static function closed(): ProjectMemoryWall
    {
        return self::wall(true);
    }

    private static function wall(bool $holds): ProjectMemoryWall
    {
        $case = new class('projectWallStub') extends TestCase {
            public function wall(bool $holds): ProjectMemoryWall
            {
                $wall = $this->createStub(ProjectMemoryWall::class);
                $wall->method('holds')->willReturn($holds);
                $wall->method('holdsChat')->willReturn($holds);
                $wall->method('holdsChatId')->willReturn($holds);

                return $wall;
            }
        };

        return $case->wall($holds);
    }
}
