<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research\Run;

use App\Service\Research\Run\Stage\DraftSentences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('outlines')]
    public function testOnlyWhatStandsAboveAStatementCounts(string $report, array $expected): void
    {
        self::assertSame($expected, array_intersect_key(array_column(DraftSentences::placed($report), 'context', 'sentence'), $expected));
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function outlines(): iterable
    {
        yield 'a nested list belongs to its item, the next item does not' => [
            "Forecast:\n\n- Monday:\n  - Rain [e1]\n- Tuesday 7 °C [e2]",
            ['Rain [e1]' => "Forecast:\nMonday:", 'Tuesday 7 °C [e2]' => 'Forecast:'],
        ];
        yield 'a paragraph inside a list item' => [
            "1. Berlin\n\n   At most 7 °C. [e1]\n\nThat is all. [e2]",
            ['At most 7 °C. [e1]' => 'Berlin', 'That is all. [e2]' => ''],
        ];
        yield 'the lines of one paragraph' => [
            "On Friday it rains. [e1]\nAt most 5 °C. [e2]\n\nIt snows. [e3]",
            ['At most 5 °C. [e2]' => 'On Friday it rains.', 'It snows. [e3]' => ''],
        ];
        yield 'a bold sentence is no heading' => [
            "**The basic plan costs 12 EUR.** [e1]\n\n**It has no limit.**\n\nIt costs 20 EUR. [e3]",
            ['It costs 20 EUR. [e3]' => ''],
        ];
        yield 'a bold line replaces the one before it and its list' => [
            "**Friday**\n\nThe wind:\n\n- 20 km/h [e1]\n\n**Saturday:**\n\n- 5 °C [e2]",
            ['20 km/h [e1]' => "**Friday**\nThe wind:", '5 °C [e2]' => '**Saturday:**'],
        ];
        yield 'a bold line right above its text is a heading' => [
            "**Friday, 1.1.**\nRain. [e1]\n\nAt most 5 °C. [e2]\n**Saturday, 2.1.**\nDry. [e3]\n\nAt most 9 °C. [e4]",
            ['Rain. [e1]' => '**Friday, 1.1.**', 'At most 5 °C. [e2]' => '**Friday, 1.1.**', 'Dry. [e3]' => '**Saturday, 2.1.**', 'At most 9 °C. [e4]' => '**Saturday, 2.1.**'],
        ];
        yield 'a bold line that cites ends the heading before it' => [
            "**Friday**\n\nRain. [e1]\n\n**Saturday** [e2]\n\nDry. [e3]",
            ['Rain. [e1]' => '**Friday**', 'Dry. [e3]' => ''],
        ];
        yield 'the opening line ends with the section' => [
            "The wind:\n\n- 20 km/h [e1]\n\n## Rain\n\n- 3 mm [e2]",
            ['3 mm [e2]' => 'Rain'],
        ];
        yield 'a table stands under its opening line, not under the list before it' => [
            "- Dry [e1]\n\nBy hour:\n\n| Hour | Rain |\n|---|---|\n| 20 | 3 mm [e2] |\n| 21 | 4 mm [e3] |\n\nWet. [e4]",
            ['| 20 | 3 mm [e2] |' => "By hour:\n| Hour | Rain |", '| 21 | 4 mm [e3] |' => "By hour:\n| Hour | Rain |", 'Wet. [e4]' => ''],
        ];
        yield 'a table inside a list item' => [
            "- Berlin\n\n  | Hour | Rain |\n  |---|---|\n  | 20 | 3 mm [e1] |\n\n\t- At noon\n\t\t- Dry [e2]",
            ['| 20 | 3 mm [e1] |' => "Berlin\n| Hour | Rain |", 'Dry [e2]' => "Berlin\nAt noon"],
        ];
        yield 'rows without titles do not take those of another table' => [
            "| Berlin | Rain |\n|---|---|\n| 20 | 3 mm [e1] |\n\n- Dry [e2]\n\n| 21 | 4 mm [e3] |",
            ['| 21 | 4 mm [e3] |' => ''],
        ];
        yield 'the titles end with their table' => [
            "| Berlin | Rain |\n|---|---|\n| 20 | 3 mm [e1] |\n\n| 21 | 4 mm [e2] |",
            ['| 21 | 4 mm [e2] |' => ''],
        ];
        yield 'a line over dashes is a heading' => [
            "# Weather\n\nParis\n---\n\n7 °C [e1]\n\nRome\n---\n\n12 °C [e2]",
            ['7 °C [e1]' => "Weather\nParis", '12 °C [e2]' => "Weather\nRome"],
        ];
        yield 'a dividing line ends the paragraph' => [
            "On Friday it rains. [e1]\n---\nAt most 5 °C. [e2]",
            ['At most 5 °C. [e2]' => ''],
        ];
    }

    #[TestWith(['Pro costs 99 EUR. [e1]', 'Pro costs 99 EUR. [e1]'])]
    #[TestWith(['Pro costs 99 EUR.', 'Pro costs 99 EUR.'])]
    #[TestWith(['- Pro costs 99 EUR', 'Pro costs 99 EUR'])]
    public function testAStatementOverADividingLineIsNoHeading(string $line, string $statement): void
    {
        self::assertSame([$statement, 'It has no limit. [e2]'], DraftSentences::split($line."\n---\nIt has no limit. [e2]"));
    }

    public function testALongParagraphKeepsWhatStandsNextToTheStatement(): void
    {
        $context = DraftSentences::placed("# Report\n\n".str_repeat('Filler words here. ', 40).'On Friday it snows. At most 1 °C. [e1]')[41]['context'];

        self::assertStringStartsWith("Report\n… ", $context);
        self::assertStringEndsWith('On Friday it snows.', $context);
        self::assertLessThan(420, mb_strlen($context));
    }
}
