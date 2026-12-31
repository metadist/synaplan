<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research\Run;

use App\Service\Research\Run\Stage\DraftSentences;
use PHPUnit\Framework\TestCase;

final class DraftSentencesTest extends TestCase
{
    public function testAStatementKnowsWhatItStandsUnder(): void
    {
        $report = <<<'MD'
            ## Today

            Rain all day. [e1]

            ## Tomorrow, 1 January

            It stays wet. [e2] At most 5 °C. [e3]

            ### Wind

            The gusts:

            - Up to 75 km/h [e4]

            It calms down later. [e5]

            **Evening**

            - Snow [e6]

            | Hour | Rain |
            |---|---|
            | 20 | 3 mm [e7] |

            ## Next week

            Dry. [e8]
            MD;

        self::assertSame([
            'Rain all day. [e1]' => 'Today',
            'It stays wet. [e2]' => 'Tomorrow, 1 January',
            'At most 5 °C. [e3]' => "Tomorrow, 1 January\nIt stays wet.",
            'The gusts:' => "Tomorrow, 1 January\nWind",
            'Up to 75 km/h [e4]' => "Tomorrow, 1 January\nWind\nThe gusts:",
            'It calms down later. [e5]' => "Tomorrow, 1 January\nWind",
            '**Evening**' => "Tomorrow, 1 January\nWind",
            'Snow [e6]' => "Tomorrow, 1 January\nWind\n**Evening**",
            '| 20 | 3 mm [e7] |' => "Tomorrow, 1 January\nWind\n**Evening**\n| Hour | Rain |",
            'Dry. [e8]' => 'Next week',
        ], array_column(DraftSentences::placed($report), 'context', 'sentence'));
    }

    public function testALongParagraphKeepsWhatStandsNextToTheStatement(): void
    {
        $context = DraftSentences::placed("# Report\n\n".str_repeat('Filler words here. ', 40).'On Friday it snows. At most 1 °C. [e1]')[41]['context'];

        self::assertStringStartsWith("Report\n… ", $context);
        self::assertStringEndsWith('On Friday it snows.', $context);
        self::assertLessThan(420, mb_strlen($context));
    }
}
