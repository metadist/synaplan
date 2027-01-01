<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

use App\Service\Document\Model\CellInsertion;
use App\Service\Document\Model\CellModel;
use App\Service\Document\Model\ChartModel;
use App\Service\Document\Model\SheetDate;
use App\Service\Document\Model\SheetModel;
use App\Service\Document\Model\SpreadsheetModel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx\FunctionPrefix;

/**
 * An uploaded .xlsx that the tools change through our own model. What differs
 * between the model before and after goes into the cells of the file itself, so
 * everything the model does not know stays as it is.
 */
final class Workbook
{
    /** Days between the two ways a workbook can count them. */
    private const DAYS_TO_1904 = 1462;

    /** What the tools are given to change; the cells of this one stay. */
    private readonly SpreadsheetModel $before;
    private ?CellStyles $styles = null;

    /** @var array<string, SheetCells> by the name of the sheet */
    private array $cells = [];

    private function __construct(
        private readonly string $path,
        private readonly WorkbookPackage $package,
        SpreadsheetModel $asRead,
    ) {
        $this->before = self::copyOf($asRead);
    }

    /** @param SpreadsheetModel $asRead the same file as our model reads it, before any change */
    public static function open(string $absolutePath, SpreadsheetModel $asRead): ?self
    {
        $package = WorkbookPackage::open($absolutePath);

        return null === $package ? null : new self($absolutePath, $package, $asRead);
    }

    /** The file as it was uploaded. */
    public function path(): string
    {
        return $this->path;
    }

    /** @throws NotInFileException when the change cannot be made in the file; then it has to be built anew */
    public function take(SpreadsheetModel $model): void
    {
        try {
            $before = self::copyOf($this->before);
            $named = [];
            foreach ($model->insertions as $insertion) {
                $named = self::movedNames($named, $insertion);
                $named[$insertion->sheet] = [...$named[$insertion->sheet] ?? [], ...new InsertedLine($this->package, $insertion)->write($this->styles())];
                $insertion->applyTo($before);
            }
            foreach ($model->sheets as $index => $sheet) {
                $old = $before->sheets[$index] ?? null;
                if (null === $old) {
                    $this->package->addSheet($sheet->name);
                } elseif ($sheet->name !== $old->name) {
                    throw new NotInFileException('The sheets of the file are not the same');
                }
                if (self::charts($sheet) !== self::charts($old)) {
                    throw new NotInFileException('A chart cannot be added to the file');
                }
                $this->cells($sheet, $old, $named[$sheet->name] ?? []);
            }
            $this->package->calculateOnLoad();
        } catch (SpreadsheetException $e) {
            throw new NotInFileException($e->getMessage(), previous: $e);
        }
    }

    /** @param array<string, array<string, string|float|int|bool|null>>|null $results of formulas, by sheet and address; null when they could not be calculated */
    public function takeResults(?array $results): void
    {
        foreach ($this->package->sheets() as $name => $part) {
            $own = $results[$name] ?? [];
            if (null === $results) {
                // An old result would look like the new one.
                $own = array_fill_keys(array_map(static fn (\DOMElement $formula): string => (string) $formula->parentElement?->getAttribute('r'), $this->package->elements($part, 'f')), null);
            }
            if ([] === $own) {
                continue;
            }
            $cells = $this->cells[$name] ??= new SheetCells($this->package->part($part));
            foreach ($own as $address => $result) {
                [$column, $row] = Coordinate::indexesFromString($address);
                $cells->result($column, $row, $result);
            }
            $this->package->touch($part);
        }
    }

    /** @throws \RuntimeException when the file cannot be written */
    public function saveAs(string $absolutePath): void
    {
        $this->package->saveAs($absolutePath);
    }

    /** @param array<string, string> $named what the first line of a table shows when the tools have written nothing there */
    private function cells(SheetModel $sheet, ?SheetModel $old, array $named): void
    {
        $changed = [];
        foreach ($sheet->cells + ($old->cells ?? []) as $address => $ignored) {
            $pair = [$old?->getCell($address), $sheet->getCell($address)];
            if ($pair[0] !== $pair[1] && $pair[0]?->toArray() !== $pair[1]?->toArray()) {
                $changed[$address] = $pair;
            }
        }
        foreach (array_diff_key($named, $changed) as $address => $name) {
            $changed[$address] = [null, new CellModel($name)];
        }
        if ([] === $changed) {
            return;
        }
        $part = $this->package->sheet($sheet->name);
        $cells = $this->cells[$sheet->name] = new SheetCells($this->package->part($part));
        $cells->release(array_keys($changed));
        uksort($changed, static fn (string $a, string $b): int => array_reverse(Coordinate::indexesFromString($a)) <=> array_reverse(Coordinate::indexesFromString($b)));
        $looks = new CellLooks($this->styles(), $cells, $old);
        $texts = $new = [];
        foreach ($changed as $address => [$was, $is]) {
            [$column, $row] = Coordinate::indexesFromString($address);
            $style = $looks->of($column, $row, $was, $is);
            $format = $this->styles()->formatOf($style);
            [$formula, $value] = [self::formulaOf($is), $this->value($is, $format)];
            $cells->write($column, $row, $formula, $value, $style);
            $texts[$address] = match (true) {
                null === $value => '',
                \is_string($value) => $value,
                default => SheetDate::text($value, $format) ?? (string) json_encode($value),
            };
            if (null === $was && '' !== (string) ($formula ?? $value)) {
                $new[] = $address;
            }
        }
        $cells->close();
        $this->package->touch($part);
        if ($this->styles()->isChanged()) {
            $this->package->touch($this->package->styles());
        }
        SheetTables::of($this->package, $part)->follow($texts, $new, $this->isCalled(...));
    }

    private function styles(): CellStyles
    {
        return $this->styles ??= new CellStyles($this->package->part($this->package->styles()));
    }

    /** In a cell that shows a day, a day written as text becomes the number it is stored as. */
    private function value(?CellModel $cell, string $format): string|float|bool|null
    {
        $value = $cell?->value;
        if (null === $value || \is_bool($value)) {
            return $value;
        }
        $number = SheetDate::number($value, $format) ?? ('number' === $cell->type && is_numeric($value) ? (float) $value : null);
        if (null === $number) {
            return \is_scalar($value) ? (string) $value : null;
        }

        return SheetDate::isDay($format) && $this->package->isFrom1904() ? $number - self::DAYS_TO_1904 : $number;
    }

    private function isCalled(string $column): bool
    {
        foreach ($this->package->sheets() as $part) {
            foreach ([$part, ...$this->package->related($part, 'table')] as $with) {
                foreach (['f', 'formula', 'formula1', 'calculatedColumnFormula', 'totalsRowFormula'] as $name) {
                    if (array_any($this->package->elements($with, $name), static fn (\DOMElement $formula): bool => str_contains($formula->textContent, '['.$column.']'))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private static function formulaOf(?CellModel $cell): ?string
    {
        $formula = ltrim((string) $cell?->formula, '= ');

        return '' === $formula ? null : FunctionPrefix::addFunctionPrefixStripEquals('='.$formula);
    }

    /** @return list<array<string, mixed>> */
    private static function charts(?SheetModel $sheet): array
    {
        return array_map(static fn (ChartModel $chart): array => $chart->toArray(), $sheet->charts ?? []);
    }

    /**
     * @param array<string, array<string, string>> $named
     *
     * @return array<string, array<string, string>>
     */
    private static function movedNames(array $named, CellInsertion $insertion): array
    {
        $moved = [];
        foreach ($named[$insertion->sheet] ?? [] as $address => $name) {
            $moved[$insertion->moved($address)] = $name;
        }

        return [$insertion->sheet => $moved] + $named;
    }

    /** The tools put a new cell in the place of an old one, so the cells themselves need no copy. */
    private static function copyOf(SpreadsheetModel $model): SpreadsheetModel
    {
        return new SpreadsheetModel(array_map(static fn (SheetModel $sheet): SheetModel => new SheetModel($sheet->name, $sheet->cells, $sheet->charts), $model->sheets), $model->activeSheet);
    }
}
