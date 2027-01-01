<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

use App\Service\Document\Model\CellInsertion;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Pushes an empty row or column into a sheet of the file. Formulas, merged
 * cells, tables, charts, pictures, comments and names that point behind it are
 * moved with it. Where the file has more than that, it is left alone.
 */
final readonly class InsertedLine
{
    /** Elements with a formula in them. */
    private const FORMULAS = ['f', 'formula', 'formula1', 'formula2', 'definedName', 'calculatedColumnFormula', 'totalsRowFormula'];
    private const RANGES = ['ref', 'sqref', 'r'];

    public function __construct(
        private WorkbookPackage $package,
        private CellInsertion $at,
    ) {
    }

    /** @return array<string, string> what the first line of a table has to show in a new column, by address */
    public function write(CellStyles $styles): array
    {
        $own = $this->package->sheet($this->at->sheet);
        $caches = $this->package->related($this->package->workbook(), 'pivotCacheDefinition');
        if ([] !== $this->package->related($own, 'pivotTable') || array_any($caches, fn (string $cache): bool => array_any($this->package->elements($cache, 'worksheetSource'), fn (\DOMElement $source): bool => $this->at->sheet === $source->getAttribute('sheet')))) {
            throw new NotInFileException('A pivot table goes by the place of its cells');
        }
        foreach ($this->package->elements($own, 'f') as $formula) {
            $range = $formula->getAttribute('ref');
            if ('' !== $range && 'shared' !== $formula->getAttribute('t') && Coordinate::rangeDimension($range) !== Coordinate::rangeDimension($this->at->moved($range))) {
                throw new NotInFileException('A formula fills the place of the new line');
            }
        }
        $named = SheetTables::of($this->package, $own)->insert($this->at);
        foreach ($this->package->sheets() as $name => $sheet) {
            new SheetCells($this->package->part($sheet))->releaseAll();
            // PHP makes a number of a name like 2027.
            $this->formulas($sheet, (string) $name);
            foreach ($this->package->related($sheet, 'table') as $table) {
                $this->formulas($table, (string) $name);
            }
            foreach ($this->package->related($sheet, 'drawing') as $drawing) {
                foreach ([...$this->package->related($drawing, 'chart'), ...$this->package->related($drawing, 'chartEx')] as $chart) {
                    // A chart always calls a cell with the name of its sheet.
                    $this->formulas($chart, '');
                }
            }
        }
        $this->formulas($this->package->workbook(), '');
        $this->leaveTheSheet($own);
        foreach ([$own, ...$this->package->related($own, 'table'), ...$this->package->related($own, 'comments'), ...$this->package->related($own, 'threadedComment')] as $part) {
            $this->ranges($part);
        }
        foreach ([$own, ...$this->package->related($own, 'drawing')] as $part) {
            $this->anchors($part);
        }
        foreach ($this->package->related($own, 'vmlDrawing') as $part) {
            $this->notes($part);
        }
        $this->at->isRow ? $this->row($own, $styles) : $this->column($own);

        return $named;
    }

    private function formulas(string $part, string $sheet): void
    {
        foreach ($this->all($part) as $element) {
            if (\in_array($element->localName, self::FORMULAS, true) && '' !== $element->textContent) {
                $moved = $this->at->formula($element->textContent, $sheet);
                if ($moved !== $element->textContent) {
                    $element->textContent = '';
                    $element->appendChild(new \DOMText($moved));
                    $this->package->touch($part);
                }
            }
        }
    }

    /** An empty line at the edge of the sheet. Where something stands in it, the tools have refused before. */
    private function leaveTheSheet(string $part): void
    {
        foreach ($this->package->elements($part, $this->at->isRow ? 'row' : 'c') as $element) {
            $at = $element->getAttribute('r');
            if ($this->at->isRow ? $this->at->dropsRow((int) $at) : str_starts_with($at, 'XFD')) {
                $element->parentNode?->removeChild($element);
            }
        }
    }

    /** A filter counts the columns from the left side of its range. */
    private function filters(string $part): void
    {
        foreach ($this->at->isRow ? [] : $this->package->elements($part, 'filterColumn') as $filter) {
            [[$left]] = Coordinate::rangeBoundaries((string) $filter->parentElement?->getAttribute('ref'));
            $column = (int) $left + (int) $filter->getAttribute('colId');
            $filter->setAttribute('colId', (string) ($this->at->movedColumn($column) - $this->at->movedColumn((int) $left)));
        }
    }

    private function ranges(string $part): void
    {
        $this->filters($part);
        foreach ($this->all($part) as $element) {
            foreach (self::RANGES as $name) {
                $range = $element->getAttribute($name);
                if ('' !== $range) {
                    $element->setAttribute($name, 'row' === $element->localName ? (string) $this->at->movedRow((int) $range) : $this->at->moved($range));
                }
            }
            if ('sqref' === $element->localName) {
                $element->textContent = $this->at->moved($element->textContent);
            } elseif ('brk' === $element->localName) {
                $isRow = 'rowBreaks' === $element->parentElement?->localName;
                $id = (int) $element->getAttribute('id');
                $element->setAttribute('id', (string) (($isRow ? $this->at->movedRow($id + 1) : $this->at->movedColumn($id + 1)) - 1));
            }
        }
        $this->package->touch($part);
    }

    /** Where pictures, charts and buttons stand. The file counts from 0 here. */
    private function anchors(string $part): void
    {
        foreach ($this->all($part) as $from) {
            if ('from' !== $from->localName) {
                continue;
            }
            $hasMoved = $this->moveCorner($from, true);
            $isPinned = \in_array($from->parentElement?->getAttribute('editAs'), ['oneCell', 'absolute'], true);
            for ($to = $from->nextSibling; null !== $to; $to = $to->nextSibling) {
                if ($to instanceof \DOMElement && 'to' === $to->localName && ($hasMoved || !$isPinned)) {
                    $this->moveCorner($to, !$hasMoved);
                }
            }
            $this->package->touch($part);
        }
    }

    /** @param bool $ask false when the other corner has moved, and this one has to */
    private function moveCorner(\DOMElement $corner, bool $ask): bool
    {
        foreach ($corner->childNodes as $child) {
            if ($child instanceof \DOMElement && ($this->at->isRow ? 'row' : 'col') === $child->localName) {
                $number = (int) $child->textContent;
                $moved = $ask ? $this->counted($number) : $number + 1;
                $child->textContent = (string) $moved;

                return $moved !== $number;
            }
        }

        return false;
    }

    /** The yellow boxes of the comments, in a format of their own. */
    private function notes(string $part): void
    {
        foreach ($this->all($part) as $element) {
            if ('Anchor' === $element->localName) {
                $place = array_map(intval(...), explode(',', $element->textContent));
                [$from, $to] = $this->at->isRow ? [2, 6] : [0, 4];
                if (isset($place[7]) && $this->counted($place[$from]) !== $place[$from]) {
                    ++$place[$from];
                    ++$place[$to];
                    $element->textContent = implode(', ', $place);
                }
            } elseif (($this->at->isRow ? 'Row' : 'Column') === $element->localName) {
                $element->textContent = (string) $this->counted((int) $element->textContent);
            }
        }
        $this->package->touch($part);
    }

    /**
     * The new row looks like the one above it, or like the one below when that
     * one is a heading. Where every other row has a colour, it goes on with that.
     */
    private function row(string $part, CellStyles $styles): void
    {
        $cells = new SheetCells($this->package->part($part));
        $row = $this->at->row;
        [$above, $second, $third, $below] = array_map($cells->styles(...), [$row - 1, $row - 2, $row - 3, $row + 1]);
        $isHeading = [] !== $above && array_all(array_filter($above), static fn (int $style): bool => $styles->isHeading($style));
        $cells->addRow($row, match (true) {
            [] === $above, $isHeading && [] !== $below => $row + 1,
            $above === $third && array_keys($above) === array_keys($second) => $row - 2,
            default => $row - 1,
        });
        $cells->close();
    }

    private function column(string $part): void
    {
        foreach ($this->package->elements($part, 'col') as $entry) {
            [$min, $max] = [(int) $entry->getAttribute('min'), (int) $entry->getAttribute('max')];
            if ($this->at->dropsColumn($min)) {
                $entry->parentNode?->removeChild($entry);
                continue;
            }
            // The new column is as wide as the one on its left.
            $entry->setAttribute('min', (string) $this->at->movedColumn($min));
            $entry->setAttribute('max', (string) ($max === $this->at->column - 1 ? $max + 1 : $this->at->movedColumn($max)));
        }
        new SheetCells($this->package->part($part))->addColumn($this->at->column);
    }

    private function counted(int $fromZero): int
    {
        return ($this->at->isRow ? $this->at->movedRow($fromZero + 1) : $this->at->movedColumn($fromZero + 1)) - 1;
    }

    /** @return list<\DOMElement> */
    private function all(string $part): array
    {
        return iterator_to_array($this->package->part($part)->getElementsByTagName('*'), false);
    }
}
