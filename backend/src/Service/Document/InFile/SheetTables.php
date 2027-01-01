<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

use App\Service\Document\Model\CellInsertion;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * The tables of one sheet. Each one keeps its range and the names of its
 * columns apart from the cells, and Excel repairs a file where the two differ.
 */
final readonly class SheetTables
{
    /** @param list<string> $parts */
    private function __construct(
        private WorkbookPackage $package,
        private array $parts,
    ) {
    }

    public static function of(WorkbookPackage $package, string $sheet): self
    {
        return new self($package, $package->related($sheet, 'table'));
    }

    /**
     * Called before the ranges are moved: a column inside of a table needs an
     * entry there.
     *
     * @return array<string, string> the name of each new column, by the address it has to stand at
     */
    public function insert(CellInsertion $insertion): array
    {
        $named = [];
        foreach ($this->parts as $part) {
            [$left, $top, $right] = $this->range($part);
            if ($insertion->isRow || $insertion->column <= $left || $insertion->column > $right) {
                continue;
            }
            $columns = $this->columns($part);
            $ids = array_map(static fn (\DOMElement $column): int => (int) $column->getAttribute('id'), $columns);
            $next = $columns[$insertion->column - $left] ?? throw new NotInFileException('The columns of a table are not complete');
            $new = WorkbookPackage::element($next, 'tableColumn');
            $new->setAttribute('id', (string) (max($ids) + 1));
            $new->setAttribute('name', $this->freeName($columns));
            if ($this->hasTop($part)) {
                $named[Coordinate::stringFromColumnIndex($insertion->column).$top] = $new->getAttribute('name');
            }
            $next->parentNode?->insertBefore($new, $next);
            $next->parentElement?->setAttribute('count', (string) (\count($columns) + 1));
            $this->package->touch($part);
        }

        return $named;
    }

    /**
     * After the cells are written: the names follow the first line of the
     * table, and lines added right below it belong to it.
     *
     * @param array<string, string>  $texts    what the changed cells show now, by address
     * @param list<string>           $new      the addresses that were empty before
     * @param callable(string): bool $isCalled whether a formula of the file calls that column
     */
    public function follow(array $texts, array $new, callable $isCalled): void
    {
        foreach ($this->parts as $part) {
            [$left, $top, $right, $bottom] = $this->range($part);
            foreach ($this->hasTop($part) ? $this->columns($part) : [] as $index => $column) {
                $now = $texts[Coordinate::stringFromColumnIndex($left + $index).$top] ?? null;
                if (null !== $now && $now !== $column->getAttribute('name')) {
                    $this->rename($part, $column, $now, $isCalled);
                }
            }
            $rows = [];
            foreach ($new as $address) {
                [$column, $row] = Coordinate::indexesFromString($address);
                if ($column >= $left && $column <= $right) {
                    $rows[$row] = true;
                }
            }
            $last = $bottom;
            while (isset($rows[$last + 1])) {
                ++$last;
            }
            if ($last > $bottom && \in_array($this->root($part)->getAttribute('totalsRowCount'), ['', '0'], true)) {
                $this->resize($part, $bottom, $last);
            }
        }
    }

    /** @param callable(string): bool $isCalled */
    private function rename(string $part, \DOMElement $column, string $name, callable $isCalled): void
    {
        $old = $column->getAttribute('name');
        $isTaken = array_any($this->columns($part), static fn (\DOMElement $other): bool => $other !== $column && 0 === strcasecmp($name, $other->getAttribute('name')));
        // A formula can call a column by its name.
        if ('' === $name || $isTaken || $isCalled($old)) {
            throw new NotInFileException('The name of a table column cannot be changed in the file');
        }
        $column->setAttribute('name', $name);
        $this->package->touch($part);
    }

    private function resize(string $part, int $from, int $to): void
    {
        $root = $this->root($part);
        foreach ([$root, ...iterator_to_array($root->getElementsByTagName('*'), false)] as $element) {
            if (\in_array($element->localName, ['table', 'autoFilter'], true)) {
                $element->setAttribute('ref', (string) preg_replace('/(?<=[A-Z])'.$from.'$/', (string) $to, $element->getAttribute('ref')));
            }
        }
        $this->package->touch($part);
    }

    /** @param list<\DOMElement> $columns */
    private function freeName(array $columns): string
    {
        $names = array_map(static fn (\DOMElement $column): string => strtolower($column->getAttribute('name')), $columns);
        $number = 1;
        while (\in_array('column'.$number, $names, true)) {
            ++$number;
        }

        return 'Column'.$number;
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} left, top, right, bottom */
    private function range(string $part): array
    {
        [[$left, $top], [$right, $bottom]] = Coordinate::rangeBoundaries($this->root($part)->getAttribute('ref'));

        return [(int) $left, (int) $top, (int) $right, (int) $bottom];
    }

    /** @return list<\DOMElement> */
    private function columns(string $part): array
    {
        return array_values(array_filter(iterator_to_array($this->root($part)->getElementsByTagName('*'), false), static fn (\DOMElement $element): bool => 'tableColumn' === $element->localName));
    }

    private function hasTop(string $part): bool
    {
        return '0' !== $this->root($part)->getAttribute('headerRowCount');
    }

    private function root(string $part): \DOMElement
    {
        return $this->package->part($part)->documentElement ?? throw new NotInFileException('A table of the file is empty');
    }
}
