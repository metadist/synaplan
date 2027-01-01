<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Render;

use App\Service\Document\Model\CellModel;
use App\Service\Document\Render\ChartPlaces;
use App\Service\Document\Render\ColumnWidths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChartPlacesTest extends TestCase
{
    /** @param list<array{string, string}> $expected */
    #[DataProvider('sheets')]
    public function testAChartNeverStandsOnWhatIsWritten(int $columns, int $rows, string $wanted, array $expected): void
    {
        $cells = [];
        for ($row = 1; $row <= $rows; ++$row) {
            foreach (\array_slice(range('A', 'J'), 0, $columns) as $column) {
                $cells[$column.$row] = new CellModel(7, 'number');
            }
        }
        // An empty cell with a colour is no reason to go elsewhere.
        $cells['F3'] ??= new CellModel(null);
        $places = new ChartPlaces($cells, new ColumnWidths($cells, static fn (string $address, CellModel $cell): mixed => $cell->value));

        self::assertSame($expected, array_map(static fn (): array => $places->next($wanted), $expected));
    }

    /** @return iterable<string, array{int, int, string, list<array{string, string}>}> */
    public static function sheets(): iterable
    {
        yield 'room beside two columns, and below the first chart' => [2, 5, 'D2', [['D2', 'L16'], ['A18', 'I32']]];
        yield 'a table in the way' => [5, 9, 'D2', [['A11', 'I25'], ['A27', 'I41']]];
        yield 'a long table in the way' => [5, 500, 'D2', [['G2', 'O16'], ['Q2', 'Y16']]];
        yield 'the place that was asked for' => [5, 9, 'G20', [['G20', 'O34']]];
        yield 'a range and capitals' => [2, 5, 'e2:l20', [['E2', 'M16']]];
        yield 'not a place' => [2, 5, 'below the table', [['D2', 'L16']]];
        yield 'the last column' => [2, 5, 'XFD1', [['XFD1', 'XFD15']]];
    }
}
