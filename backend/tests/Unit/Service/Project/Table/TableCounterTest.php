<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Table;

use App\Service\Project\Table\TableCounter;
use App\Service\Project\Table\TableSheet;
use PHPUnit\Framework\TestCase;

/**
 * The numbers the server hands a project chat for a table: how many rows,
 * how often each value of a column with few values, how often two such
 * values together, and the sum of a column of numbers.
 */
final class TableCounterTest extends TestCase
{
    public function testItCountsRowsValuesAndTwoValuesTogether(): void
    {
        $lines = (new TableCounter())->lines(new TableSheet('', ['Name', 'Status', 'Food'], [
            ['Anna', 'yes', 'Fish'],
            ['Ben', 'yes', 'Vegan'],
            ['Clara', 'no', 'Vegan'],
            ['David', 'yes', 'Vegan'],
            ['Eva', 'open', 'Fish'],
            ['Felix', 'yes', 'Fish'],
        ]));

        self::assertSame([
            '6 rows. Columns: Name, Status, Food',
            '- Status: yes 4 · no 1 · open 1',
            '- Food: Fish 3 · Vegan 3',
            '- Status and Food: yes + Fish 2 · yes + Vegan 2 · no + Vegan 1 · open + Fish 1',
        ], $lines);
    }

    public function testAColumnWithManyDifferentValuesIsNotListed(): void
    {
        $rows = [];
        for ($i = 1; $i <= 40; ++$i) {
            $rows[] = ['Guest '.$i, 0 === $i % 2 ? 'yes' : 'no'];
        }

        $lines = (new TableCounter())->lines(new TableSheet('', ['Name', 'Status'], $rows));

        self::assertSame(['40 rows. Columns: Name, Status', '- Status: no 20 · yes 20'], $lines);
    }

    public function testAnEmptyCellIsCountedAsEmpty(): void
    {
        $lines = (new TableCounter())->lines(new TableSheet('', ['Name', 'Status'], [['Anna', 'yes'], ['Ben', ''], ['Clara', 'yes']]));

        self::assertContains('- Status: yes 2 · (empty) 1', $lines);
    }

    public function testAColumnOfNumbersIsAddedUp(): void
    {
        $lines = (new TableCounter())->lines(new TableSheet('', ['Item', 'Cost', 'Seats'], [
            ['Cake', '80,50', '12'],
            ['Room', '1.200,00', '120'],
            ['Band', '650', '4'],
            ['Wine', '', '0'],
        ]));

        self::assertContains('- Cost: sum 1930.50 · smallest 80.50 · largest 1200.00 · 3 numbers, 1 empty', $lines);
        self::assertContains('- Seats: sum 136 · smallest 0 · largest 120 · 4 numbers', $lines);
    }

    public function testMoneySignsAndEnglishNumbersAreRead(): void
    {
        $lines = (new TableCounter())->lines(new TableSheet('', ['Item', 'Cost'], [['Cake', '€ 80.50'], ['Room', '1,200.00 EUR'], ['Band', '-50.5']]));

        self::assertContains('- Cost: sum 1230.00 · smallest -50.50 · largest 1200.00 · 3 numbers', $lines);
    }

    public function testANumberThatCanBeReadTwoWaysIsNotAddedUp(): void
    {
        $counter = new TableCounter();

        // 1.234 is one thousand two hundred thirty-four in German and a little over one in English.
        $ambiguous = $counter->lines(new TableSheet('', ['Item', 'Cost'], [['Cake', '1.234'], ['Room', '2.500'], ['Band', '900']]));
        // One column, both ways of writing a decimal.
        $mixed = $counter->lines(new TableSheet('', ['Item', 'Cost'], [['Cake', '1,50'], ['Room', '2.50'], ['Band', '3']]));
        $words = $counter->lines(new TableSheet('', ['Item', 'Cost'], [['Cake', '80'], ['Room', 'on request'], ['Band', '650']]));

        foreach ([$ambiguous, $mixed, $words] as $lines) {
            self::assertSame([], array_filter($lines, static fn (string $line): bool => str_contains($line, 'sum')));
        }
    }

    public function testATypedLineOfTotalsIsNotCountedAsARow(): void
    {
        foreach (['Total', 'Summe:', ''] as $label) {
            $lines = (new TableCounter())->lines(new TableSheet('', ['Item', 'Cost', 'Seats'], [
                ['Cake', '80.00', '0'],
                ['Room', '400.00', '120'],
                ['Band', '20.50', '4'],
                [$label, '500.50', '124'],
            ]));

            self::assertSame([
                '3 rows. Columns: Item, Cost, Seats',
                TableCounter::TOTALS_LEFT_OUT,
                '- Cost: sum 500.50 · smallest 20.50 · largest 400.00 · 3 numbers',
                '- Seats: sum 124 · smallest 0 · largest 120 · 3 numbers',
            ], $lines, 'label "'.$label.'"');
        }
    }

    public function testALastRowWithANameOfItsOwnStaysARow(): void
    {
        $lines = (new TableCounter())->lines(new TableSheet('', ['Item', 'Cost'], [
            ['Cake', '80'],
            ['Room', '400'],
            ['Deposit', '480'],
        ]));

        self::assertSame('3 rows. Columns: Item, Cost', $lines[0]);
        self::assertContains('- Cost: sum 960 · smallest 80 · largest 480 · 3 numbers', $lines);
    }

    public function testALastRowThatAddsUpOnlyOneOfItsNumbersStaysARow(): void
    {
        $lines = (new TableCounter())->lines(new TableSheet('', ['Item', 'Cost', 'Seats'], [
            ['Cake', '80', '1'],
            ['Room', '400', '2'],
            ['', '480', '7'],
        ]));

        self::assertSame('3 rows. Columns: Item, Cost, Seats', $lines[0]);
        self::assertNotContains(TableCounter::TOTALS_LEFT_OUT, $lines);
    }

    public function testTheListOfPairsStaysShort(): void
    {
        $rows = [];
        for ($i = 0; $i < 200; ++$i) {
            $rows[] = ['a'.($i % 9), 'b'.($i % 10), 'c'.($i % 11), 'd'.($i % 12)];
        }

        $text = implode("\n", (new TableCounter())->lines(new TableSheet('', ['A', 'B', 'C', 'D'], $rows)));

        self::assertLessThanOrEqual(TableCounter::MAX_CHARS, mb_strlen($text));
        self::assertStringContainsString('- A: ', $text);
        self::assertStringContainsString('- D: ', $text);
    }
}
