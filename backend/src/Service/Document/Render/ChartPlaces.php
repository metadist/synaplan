<?php

declare(strict_types=1);

namespace App\Service\Document\Render;

use App\Service\Document\Model\CellModel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Where the charts of a sheet stand. The place that was asked for, unless it
 * is over a filled cell or another chart: then below everything, or beside it
 * when that would be far down.
 */
final class ChartPlaces
{
    private const USUAL = 'D2';
    /** In usual columns. */
    private const WIDE = 8;
    private const HIGH = 14;
    /** As many lines as one sees at once. */
    private const SEEN = 40;

    /** @var list<array{int, int, int, int}> left, top, right, bottom */
    private array $taken = [];
    private int $lastColumn = 0;
    private int $lastRow = 0;

    /** @param array<string, CellModel> $cells */
    public function __construct(array $cells, private readonly ColumnWidths $widths)
    {
        foreach ($cells as $address => $cell) {
            if (\in_array($cell->value, [null, ''], true) && '' === (string) $cell->formula) {
                continue;
            }
            [$column, $row] = Coordinate::indexesFromString($address);
            $this->take([$column, $row, $column, $row]);
        }
    }

    /** @return array{string, string} the first and the last cell of the next chart */
    public function next(string $wanted): array
    {
        $place = $this->at(...self::cell($wanted));
        if (!$this->isFree($place)) {
            $beside = $this->at(min($this->lastColumn + 2, ColumnWidths::LAST), 2);
            $place = $this->lastRow > self::SEEN && $this->isFree($beside) ? $beside : $this->at(1, $this->lastRow + 2);
        }
        $this->take($place);

        return [
            Coordinate::stringFromColumnIndex($place[0]).$place[1],
            Coordinate::stringFromColumnIndex($place[2]).$place[3],
        ];
    }

    /** @return array{int, int} */
    private static function cell(string $address): array
    {
        $isCell = 1 === preg_match('/^\$?([A-Z]{1,3})\$?([1-9]\d{0,6})(?=:|$)/i', trim($address), $found);
        [$column, $row] = Coordinate::indexesFromString($isCell ? $found[1].$found[2] : self::USUAL);

        return [min($column, ColumnWidths::LAST), $row];
    }

    /** @return array{int, int, int, int} */
    private function at(int $left, int $top): array
    {
        $right = $left;
        for ($width = 0.0; $width < self::WIDE * ColumnWidths::USUAL && $right < ColumnWidths::LAST; ++$right) {
            $width += $this->widths->of($right);
        }

        return [$left, $top, $right, $top + self::HIGH];
    }

    /** @param array{int, int, int, int} $place */
    private function isFree(array $place): bool
    {
        foreach ($this->taken as [$left, $top, $right, $bottom]) {
            if ($left <= $place[2] && $right >= $place[0] && $top <= $place[3] && $bottom >= $place[1]) {
                return false;
            }
        }

        return true;
    }

    /** @param array{int, int, int, int} $place */
    private function take(array $place): void
    {
        $this->taken[] = $place;
        $this->lastColumn = max($this->lastColumn, $place[2]);
        $this->lastRow = max($this->lastRow, $place[3]);
    }
}
