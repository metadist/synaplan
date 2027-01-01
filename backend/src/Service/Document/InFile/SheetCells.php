<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

use App\Service\Document\Model\FormulaText;
use App\Service\Document\Tool\A1Helper;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/** The cells of one sheet in its XML. Everything around them stays as it is. */
final class SheetCells
{
    /** More does not fit into a cell. */
    private const MAX_CHARS = 32_767;

    /** @var array<int, \DOMElement> by number, in order */
    private array $rows = [];

    /** @var array<int, array<int, \DOMElement>> by row and column, for the rows somebody asked for */
    private array $cells = [];
    private readonly \DOMElement $data;
    private bool $hasGrown = false;

    public function __construct(private readonly \DOMDocument $sheet)
    {
        $this->data = $this->first('sheetData') ?? throw new NotInFileException('The sheet has no cells');
        $number = 0;
        foreach ($this->data->childNodes as $row) {
            if ($row instanceof \DOMElement) {
                $number = '' === $row->getAttribute('r') ? $number + 1 : self::number($row->getAttribute('r'));
                $row->setAttribute('r', (string) $number);
                $this->rows[$number] = $row;
            }
        }
        $this->addressAll();
    }

    public function has(int $column, int $row): bool
    {
        return isset($this->row($row)[$column]);
    }

    /** The number of its look in the styles of the file. */
    public function styleOf(int $column, int $row): int
    {
        return (int) ($this->row($row)[$column] ?? null)?->getAttribute('s');
    }

    /** @return array<int, int> the looks of a row by column */
    public function styles(int $row): array
    {
        return array_map(static fn (\DOMElement $cell): int => (int) $cell->getAttribute('s'), $this->row($row));
    }

    /** The look of a cell that is not there yet, when the file says so for the whole row or column. */
    public function styleAround(int $column, int $row): int
    {
        $line = $this->rows[$row] ?? null;
        if (null !== $line && \in_array($line->getAttribute('customFormat'), ['1', 'true'], true)) {
            return (int) $line->getAttribute('s');
        }
        foreach ($this->first('cols')->childNodes ?? [] as $entry) {
            if ($entry instanceof \DOMElement && (int) $entry->getAttribute('min') <= $column && $column <= (int) $entry->getAttribute('max')) {
                return (int) $entry->getAttribute('style');
            }
        }

        return 0;
    }

    /** An empty row that looks like another one. */
    public function addRow(int $row, int $like): void
    {
        foreach ($this->styles($like) as $column => $style) {
            $this->insert($column, $row)->setAttribute('s', (string) $style);
        }
        foreach (isset($this->rows[$row]) ? ['ht', 'customHeight', 's', 'customFormat'] : [] as $about) {
            $value = $this->rows[$like]->getAttribute($about);
            if ('' !== $value) {
                $this->rows[$row]->setAttribute($about, $value);
            }
        }
    }

    /** An empty column that looks like the one on its left, the first one like the one on its right. */
    public function addColumn(int $column): void
    {
        foreach ($this->rows as $row => $line) {
            $line->removeAttribute('spans');
            $style = $this->styleOf($column > 1 ? $column - 1 : $column + 1, $row);
            if (0 !== $style) {
                $this->insert($column, $row)->setAttribute('s', (string) $style);
            }
        }
    }

    /** Gives every cell a formula of its own. */
    public function releaseAll(): void
    {
        $this->release(array_map(static fn (\DOMNameSpaceNode|\DOMNode $address): string => (string) $address->nodeValue, iterator_to_array(new \DOMXPath($this->sheet)->query('//*[local-name()="f"][@t="shared"][@ref]/../@r') ?: [], false)));
    }

    /**
     * Several cells can share one formula, and only the first of them holds
     * it. When that one is overwritten, each other one gets the formula written
     * out. A formula that fills a whole range cannot lose one of its cells.
     *
     * @param list<string> $addresses
     */
    public function release(array $addresses): void
    {
        $shared = [];
        foreach (new \DOMXPath($this->sheet)->query('//*[local-name()="f"][@t]') ?: [] as $formula) {
            $cell = $formula->parentNode;
            if (!$formula instanceof \DOMElement || !$cell instanceof \DOMElement) {
                continue;
            }
            $at = $cell->getAttribute('r');
            $range = $formula->getAttribute('ref');
            if ('shared' === $formula->getAttribute('t')) {
                $shared[$formula->getAttribute('si')][$at] = $formula;
            } elseif ('' !== $range && $range !== $at && array_any($addresses, static fn (string $address): bool => Coordinate::coordinateIsInsideRange($range, $address))) {
                throw new NotInFileException('The cell is a part of a formula for a whole range');
            }
        }
        foreach ($shared as $formulas) {
            $first = array_find_key($formulas, static fn (\DOMElement $formula): bool => '' !== $formula->getAttribute('ref'));
            if (null !== $first && \in_array($first, $addresses, true)) {
                self::writeOut($formulas, $first);
            }
        }
    }

    public function write(int $column, int $row, ?string $formula, string|float|bool|null $value, int $style): void
    {
        $isNothing = null === $formula && (null === $value || '' === $value);
        if ($isNothing && !$this->has($column, $row)) {
            return;
        }
        $cell = $this->row($row)[$column] ?? $this->insert($column, $row);
        while (null !== $cell->firstChild) {
            $cell->removeChild($cell->firstChild);
        }
        foreach (['t', 'cm', 'vm'] as $about) {
            $cell->removeAttribute($about);
        }
        0 === $style ? $cell->removeAttribute('s') : $cell->setAttribute('s', (string) $style);
        if (null !== $formula) {
            self::append($cell, 'f', $formula);
        } elseif (\is_string($value) && !$isNothing) {
            $cell->setAttribute('t', 'inlineStr');
            $text = self::append(self::append($cell, 'is'), 't', $value);
            $text->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        } elseif (!$isNothing) {
            self::store($cell, $value);
        }
    }

    /**
     * The result of a formula that is there, for a program that shows the file
     * without calculating it. Without one the program has to calculate.
     */
    public function result(int $column, int $row, string|float|int|bool|null $value): void
    {
        $cell = $this->row($row)[$column] ?? null;
        $formula = null;
        foreach (iterator_to_array($cell->childNodes ?? new \ArrayIterator(), false) as $child) {
            'f' === $child->localName ? $formula = $child : $cell?->removeChild($child);
        }
        if (null === $cell || null === $formula) {
            return;
        }
        null === $value ? $cell->removeAttribute('t') : self::store($cell, $value);
    }

    /** The size of the sheet as it stood in the file is no longer true. Nobody needs it. */
    public function close(): void
    {
        $size = $this->hasGrown ? $this->first('dimension') : null;
        $size?->parentNode?->removeChild($size);
    }

    private static function store(\DOMElement $cell, string|float|int|bool|null $value): void
    {
        $type = match (true) {
            \is_bool($value) => 'b',
            \is_string($value) => 1 === preg_match('~^#[A-Z0-9/]+[!?]?$~', $value) ? 'e' : 'str',
            default => null,
        };
        null === $type ? $cell->removeAttribute('t') : $cell->setAttribute('t', $type);
        self::append($cell, 'v', match (true) {
            \is_bool($value) => $value ? '1' : '0',
            \is_float($value) => (string) json_encode($value),
            default => (string) $value,
        });
    }

    private function insert(int $column, int $row): \DOMElement
    {
        $this->hasGrown = true;
        $line = $this->rows[$row] ?? null;
        if (null === $line) {
            $line = WorkbookPackage::element($this->data, 'row');
            $line->setAttribute('r', (string) $row);
            $next = array_find_key($this->rows, static fn (\DOMElement $other, int $number): bool => $number > $row);
            $this->data->insertBefore($line, null === $next ? null : $this->rows[$next]);
            $this->rows[$row] = $line;
            ksort($this->rows);
            $this->cells[$row] = [];
        }
        $cells = $this->row($row);
        $line->removeAttribute('spans');
        $cell = WorkbookPackage::element($line, 'c');
        $cell->setAttribute('r', A1Helper::columnLetter($column).$row);
        $next = array_find_key($cells, static fn (\DOMElement $other, int $number): bool => $number > $column);
        $line->insertBefore($cell, null === $next ? null : $cells[$next]);
        $this->cells[$row][$column] = $cell;
        ksort($this->cells[$row]);

        return $cell;
    }

    /** Some programs leave out the addresses: then a cell stands right behind the one before it. */
    private function addressAll(): void
    {
        foreach (new \DOMXPath($this->sheet)->query('//*[local-name()="c"][not(@r)]/..') ?: [] as $row) {
            $column = 0;
            foreach ($row->childNodes as $cell) {
                if ($row instanceof \DOMElement && $cell instanceof \DOMElement && 'c' === $cell->localName) {
                    $at = A1Helper::split($cell->getAttribute('r'));
                    $column = null === $at ? $column + 1 : A1Helper::columnIndex($at[0]);
                    $cell->setAttribute('r', A1Helper::columnLetter($column).$row->getAttribute('r'));
                }
            }
        }
    }

    /** @return array<int, \DOMElement> by column, in order */
    private function row(int $row): array
    {
        if (!isset($this->cells[$row])) {
            $cells = [];
            foreach (($this->rows[$row] ?? null)->childNodes ?? [] as $cell) {
                if ($cell instanceof \DOMElement && 'c' === $cell->localName) {
                    $at = A1Helper::split($cell->getAttribute('r')) ?? throw new NotInFileException('A cell does not say where it is');
                    $cells[A1Helper::columnIndex($at[0])] = $cell;
                }
            }
            $this->cells[$row] = $cells;
        }

        return $this->cells[$row];
    }

    /** @param array<string, \DOMElement> $formulas by the address of their cell */
    private static function writeOut(array $formulas, string $first): void
    {
        [$column, $row] = Coordinate::indexesFromString($first);
        $text = $formulas[$first]->textContent;
        foreach ($formulas as $address => $formula) {
            [$toColumn, $toRow] = Coordinate::indexesFromString($address);
            $formula->textContent = '';
            $formula->appendChild(new \DOMText(FormulaText::at($text, $toColumn - $column, $toRow - $row)));
            foreach (['t', 'si', 'ref'] as $about) {
                $formula->removeAttribute($about);
            }
        }
    }

    private static function append(\DOMElement $to, string $name, string $text = ''): \DOMElement
    {
        $element = WorkbookPackage::element($to, $name);
        $text = mb_substr((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', mb_scrub($text, 'UTF-8')), 0, self::MAX_CHARS);
        if ('' !== $text) {
            $element->appendChild(new \DOMText($text));
        }
        $to->appendChild($element);

        return $element;
    }

    private function first(string $name): ?\DOMElement
    {
        foreach ($this->sheet->documentElement->childNodes ?? [] as $child) {
            if ($child instanceof \DOMElement && $name === $child->localName) {
                return $child;
            }
        }

        return null;
    }

    private static function number(string $row): int
    {
        return ctype_digit($row) ? (int) $row : throw new NotInFileException('A row does not say where it is');
    }
}
