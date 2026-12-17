<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Execution;

use App\Service\Tool\Execution\ToolLimits;
use PHPUnit\Framework\TestCase;

final class ToolLimitsTest extends TestCase
{
    public function testClampKeepsAShortResult(): void
    {
        self::assertSame('Updated 1 cells', ToolLimits::clamp('Updated 1 cells'));
    }

    public function testClampMarksTheCutWithAnEllipsis(): void
    {
        $clamped = ToolLimits::clamp(str_repeat('A', ToolLimits::RESULT_CHARS + 1000));

        self::assertSame(ToolLimits::RESULT_CHARS + 1, mb_strlen($clamped));
        self::assertSame('…', mb_substr($clamped, -1));
    }

    public function testClampToKeepsAResultWithinItsRoomAndCutsAtTheRoom(): void
    {
        $page = str_repeat('A', 40_000);

        self::assertSame($page, ToolLimits::clampTo($page, 40_000));
        self::assertSame(30_001, mb_strlen(ToolLimits::clampTo($page, 30_000)));
    }

    public function testClampToNeverCutsBelowTheStandardRoom(): void
    {
        $text = str_repeat('A', ToolLimits::RESULT_CHARS);

        self::assertSame($text, ToolLimits::clampTo($text, 100));
    }
}
