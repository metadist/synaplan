<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Render;

use App\Service\Document\Model\CellModel;
use App\Service\Document\Model\StyleModel;
use App\Service\Document\Render\ColumnWidths;
use PHPUnit\Framework\TestCase;

final class ColumnWidthsTest extends TestCase
{
    public function testAColumnIsAsWideAsTheLongestThingInIt(): void
    {
        $widths = $this->widths([
            'A1' => new CellModel('Offer for the boat shed at the lake'),
            'A3' => new CellModel('Oak timber, planed'), 'B3' => new CellModel(46398, 'number', null, 'dd.mm.yyyy'), 'C3' => new CellModel(1040, 'number', null, '#,##0.00 "EUR"'), 'D3' => new CellModel(3, 'number'),
            'A4' => new CellModel('Nut'), 'B4' => new CellModel(1, 'number'), 'C4' => new CellModel(5, 'number', null, '0.00'),
        ]);

        self::assertSame([1 => 21.0, 2 => 13.0, 3 => 15.0], $widths->wide(), 'The title has room beside it.');
        self::assertSame((float) ColumnWidths::USUAL, $widths->of(4));
    }

    public function testALongTextDoesNotPushTheRestOutOfTheWindow(): void
    {
        $widths = $this->widths(['A1' => new CellModel(str_repeat('word ', 40)), 'B1' => new CellModel('x')]);

        self::assertSame(60.0, $widths->of(1));
    }

    public function testTheLastColumnHasNothingBesideIt(): void
    {
        self::assertSame([], $this->widths(['XFD1' => new CellModel('The end of the sheet')])->wide());
    }

    /** Excel rounds such a number to the room there is. */
    public function testALongFractionWithoutAFormatNeedsNoRoom(): void
    {
        self::assertSame(14.0, $this->widths(['A1' => new CellModel(1 / 3, 'number')])->of(1));
    }

    public function testBoldSignsAndLinesInACellCount(): void
    {
        $widths = $this->widths([
            'A1' => new CellModel('Price per piece', 'string', null, null, new StyleModel(bold: true)), 'B1' => new CellModel("Price\nper piece and box"), 'C1' => new CellModel(0, 'number', '=A1'),
        ]);

        self::assertSame([1 => 20.0, 2 => 20.0], $widths->wide());
    }

    /** @param array<string, CellModel> $cells */
    private function widths(array $cells): ColumnWidths
    {
        return new ColumnWidths($cells, static fn (string $address, CellModel $cell): mixed => $cell->value);
    }
}
