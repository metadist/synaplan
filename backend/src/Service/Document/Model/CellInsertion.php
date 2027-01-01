<?php

declare(strict_types=1);

namespace App\Service\Document\Model;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\ReferenceHelper;

/**
 * One empty row or column pushed into a sheet. Everything that names a cell
 * behind it has to name the cell where it stands now.
 */
final readonly class CellInsertion
{
    private const LAST_COLUMN = 16_384;
    private const LAST_ROW = 1_048_576;
    private const LAST_LINE = '/"(?:[^"]|"")*"|\'(?:[^\']|\'\')*\'|(?<=[A-Z$:])1048576(?!\d)|(?<![\w.$])\$?XFD(?![A-Z_.(])/i';
    private const TEXT_OR_OTHER_SHEET = '/"(?:[^"]|"")*"|(?:\'(?:[^\']|\'\')+\'|[^\s"\'!(),;:+\-*\/^&=<>{}]+)!(?:\$?[A-Z]{1,3}\$?\d+(?::\$?[A-Z]{1,3}\$?\d+)?|\$?\d+:\$?\d+|\$?[A-Z]{1,3}:\$?[A-Z]{1,3})/i';

    private function __construct(
        public string $sheet,
        public int $column,
        public int $row,
        public bool $isRow,
    ) {
    }

    public static function row(string $sheet, int $row): self
    {
        return new self($sheet, 1, $row, true);
    }

    public static function column(string $sheet, int $column): self
    {
        return new self($sheet, $column, 1, false);
    }

    /** A column and a row as they are called afterwards. What reaches to the edge of the sheet still does. */
    public function movedColumn(int $column): int
    {
        return !$this->isRow && $column >= $this->column ? min(self::LAST_COLUMN, $column + 1) : $column;
    }

    public function movedRow(int $row): int
    {
        return $this->isRow && $row >= $this->row ? min(self::LAST_ROW, $row + 1) : $row;
    }

    /** Whether the line is the one that the new one pushes out of the sheet. */
    public function dropsColumn(int $column): bool
    {
        return !$this->isRow && self::LAST_COLUMN === $column;
    }

    public function dropsRow(int $row): bool
    {
        return $this->isRow && self::LAST_ROW === $row;
    }

    /** One address or several ranges with a space between them, as the XML lists them. */
    public function moved(string $ranges): string
    {
        return (string) preg_replace_callback('/([A-Z]{1,3})(\d+)/', fn (array $cell): string => Coordinate::stringFromColumnIndex($this->movedColumn(Coordinate::columnIndexFromString($cell[1]))).$this->movedRow((int) $cell[2]), $ranges);
    }

    /** @param string $of the sheet the formula stands on; what it calls by no sheet is there */
    public function formula(string $formula, string $of): string
    {
        if (0 === strcasecmp($of, $this->sheet)) {
            return $this->references($formula);
        }

        // On another sheet only what is called with the name of this one moves.
        return (string) preg_replace_callback(self::TEXT_OR_OTHER_SHEET, fn (array $part): string => '"' === $part[0][0] ? $part[0] : $this->references($part[0]), $formula);
    }

    /** @throws SpreadsheetException when a cell would be pushed over the edge of the sheet; nothing is changed then */
    public function applyTo(SpreadsheetModel $model): void
    {
        $moved = [];
        foreach ($model->sheets as $index => $sheet) {
            $isHere = 0 === strcasecmp($sheet->name, $this->sheet);
            $cells = [];
            foreach ($sheet->cells as $address => $cell) {
                [$column, $row] = Coordinate::indexesFromString($address);
                if ($isHere && ($this->dropsColumn($column) || $this->dropsRow($row))) {
                    if (null !== $cell->formula || !\in_array($cell->value, [null, ''], true)) {
                        throw new SpreadsheetException('The sheet is used up to its edge');
                    }
                    continue;
                }
                $formula = null === $cell->formula ? null : $this->formula($cell->formula, $sheet->name);
                $cells[$isHere ? $this->moved($address) : $address] = $formula === $cell->formula ? $cell : new CellModel($cell->value, $cell->type, $formula, $cell->numberFormat, $cell->style);
            }
            $charts = !$isHere ? $sheet->charts : array_map(fn (ChartModel $chart): ChartModel => new ChartModel($chart->id, $chart->type, $chart->title, $this->moved($chart->categoriesRange), $this->moved($chart->valuesRange), $this->moved($chart->anchor)), $sheet->charts);
            $moved[$index] = [$cells, $charts];
        }
        foreach ($moved as $index => [$cells, $charts]) {
            $model->sheets[$index]->cells = $cells;
            $model->sheets[$index]->charts = $charts;
        }
    }

    private function references(string $formula): string
    {
        // The last line has no next one, so the one before it is moved there.
        $formula = (string) preg_replace_callback(self::LAST_LINE, fn (array $part): string => match (true) {
            '1048576' === $part[0] => $this->isRow ? '1048575' : $part[0],
            'XFD' === strtoupper(ltrim($part[0], '$')) => $this->isRow ? $part[0] : substr($part[0], 0, -1).'C',
            default => $part[0],
        }, $formula);

        return ReferenceHelper::getInstance()->updateFormulaReferences($formula, Coordinate::stringFromColumnIndex($this->column).$this->row, $this->isRow ? 0 : 1, $this->isRow ? 1 : 0, $this->sheet, true);
    }
}
