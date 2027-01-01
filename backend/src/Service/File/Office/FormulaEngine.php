<?php

declare(strict_types=1);

namespace App\Service\File\Office;

use App\Service\Document\InFile\TableNames;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Render\XlsxRenderer;
use PhpOffice\PhpSpreadsheet\Calculation\Calculation;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Psr\Log\NullLogger;

/**
 * Calculates the formulas of a workbook. Runs only inside
 * `bin/spreadsheet-formulas.php`, which {@see FormulaProcess} starts.
 *
 * A formula comes from an uploaded file or from a model, and a short one can
 * ask for any amount of memory. PHP cannot catch running out of memory: it
 * ends the process, and with it the request or the worker it happens in.
 */
final readonly class FormulaEngine
{
    private const SOMETHING = 987_654;
    private const OTHER_FILE = '/(?:\'[^\']*\[\d+\](?:[^\']|\'\')*\'|\[\d+\][^!\s(),]*)!\$?[A-Z]{1,3}\$?\d+(?::\$?[A-Z]{1,3}\$?\d+)?/i';

    /**
     * @param bool $calculate false to go by the results that the file holds
     */
    public function text(string $path, string $extension, int $maxRows, bool $calculate): string
    {
        $logger = new NullLogger();

        return (new StructuredTextExtractor($logger, new FormulaProcess($logger), $maxRows))
            ->readSpreadsheet($path, $extension, $calculate ? $this : null);
    }

    public function render(SpreadsheetModel $model, string $path): void
    {
        (new XlsxRenderer())->render($model, $path, calculate: static fn (Cell $cell): mixed => $cell->getCalculatedValue());
    }

    /**
     * What the formulas of an .xlsx show now that they did not show before.
     * Both files are calculated: where this library and the program that wrote
     * the file do not agree, the result of that program stays.
     *
     * @return array<string, array<string, string|float|int|bool|null>> by sheet and address
     *                                                                  Null where the result hangs on a
     *                                                                  function this library does not know
     */
    public function changedResults(string $before, string $after): array
    {
        $old = $this->results($before);
        $changed = [];
        foreach ($this->results($after) as $sheet => $results) {
            foreach ($results as $address => $result) {
                if (null === $result || $result !== ($old[$sheet][$address] ?? null)) {
                    $changed[$sheet][$address] = $result;
                }
            }
        }

        return $changed;
    }

    /** @return array<string, array<string, string|float|int|bool|null>> */
    private function results(string $path): array
    {
        $workbook = IOFactory::createReader(IOFactory::READER_XLSX)->load($path);
        $this->calculate($workbook, $path);
        $results = self::read($workbook);
        if (self::forgetUnknown($workbook)) {
            // For those the library takes what the file holds, which may be the result before the change. With
            // something else there, every cell that depends on one of them has another result as well.
            Calculation::getInstance($workbook)->clearCalculationCache();
            $this->calculate($workbook, $path);
            foreach (self::read($workbook) as $sheet => $others) {
                foreach ($others as $address => $other) {
                    $results[$sheet][$address] = $other === $results[$sheet][$address] ? $other : null;
                }
            }
        }
        $workbook->disconnectWorksheets();

        return $results;
    }

    /** @return array<string, array<string, string|float|int|bool|null>> */
    private static function read(Spreadsheet $workbook): array
    {
        $results = [];
        foreach (self::formulaCells($workbook) as $cell) {
            $result = $cell->getOldCalculatedValue();
            $isKnown = \is_scalar($result) && '#NAME?' !== $result && $result !== $cell->getValue() && (!\is_float($result) || is_finite($result));
            $results[$cell->getWorksheet()->getTitle()][$cell->getCoordinate()] = $isKnown ? $result : null;
        }

        return $results;
    }

    /** Puts something else in the place of every result the library cannot calculate. */
    private static function forgetUnknown(Spreadsheet $workbook): bool
    {
        $isAny = false;
        foreach (self::formulaCells($workbook) as $cell) {
            if (self::isUnknown((string) $cell->getValueString())) {
                $old = $cell->getOldCalculatedValue();
                $cell->setCalculatedValue(\is_int($old) || \is_float($old) ? -$old - self::SOMETHING : self::SOMETHING, false);
                $isAny = true;
            }
        }

        return $isAny;
    }

    private static function isUnknown(string $formula): bool
    {
        $formula = (string) preg_replace('/"(?:[^"]|"")*"/', '""', $formula);
        // A value from another file is as good as before, unless the formula does more with it.
        $own = (string) preg_replace(self::OTHER_FILE, '', $formula);
        preg_match_all('/([A-Z_][\w.]*)\s*\(/i', $own, $functions);

        return ($own !== $formula && 1 === preg_match('/[A-Z]\$?\d/i', $own))
            || array_any($functions[1], static fn (string $name): bool => !Calculation::getInstance()->isImplemented((string) preg_replace('/^(?:_xlfn\.|_xlws\.)+/i', '', $name)));
    }

    /**
     * Replaces the result that the file holds for a formula. It is no proof:
     * some programs store 0 for every formula and leave the calculation to the
     * program that opens the file.
     *
     * @param string $path the file the workbook was read from
     */
    public function calculate(Spreadsheet $workbook, string $path): void
    {
        $called = self::nameCells($workbook, TableNames::of($path));
        $results = [];
        foreach (self::formulaCells($workbook) as $cell) {
            // Read first: the library moves on to other cells while it calculates.
            [$sheet, $coordinate, $formula] = [$cell->getWorksheet(), $cell->getCoordinate(), $cell->getValue()];
            try {
                $result = $cell->getCalculatedValue();
            } catch (\Throwable) {
                $result = null;
            }
            // A formula without a result stands for itself.
            $results[] = [$sheet, $coordinate, $result ?? $formula];
        }
        // Not before all are calculated: the library falls back to the result of a cell it cannot calculate.
        foreach ($results as [$sheet, $coordinate, $result]) {
            $cell = $sheet->getCell($coordinate);
            $formula = $called[$sheet->getTitle()][$coordinate] ?? null;
            if (null !== $formula) {
                $result = $result === $cell->getValue() ? $formula : $result;
                $cell = $cell->setValueExplicit($formula, DataType::TYPE_FORMULA);
            }
            $cell->setCalculatedValue($result, false);
        }
    }

    /**
     * Puts cells in the place of the tables the formulas call, for as long as
     * they are calculated.
     *
     * @return array<string, array<string, string>> the formulas as the file has them, by sheet and address
     */
    private static function nameCells(Spreadsheet $workbook, TableNames $tables): array
    {
        $called = [];
        foreach (self::formulaCells($workbook) as $cell) {
            [$sheet, $coordinate, $formula] = [$cell->getWorksheet()->getTitle(), $cell->getCoordinate(), $cell->getValueString()];
            $named = $tables->resolve($formula, $sheet, $coordinate);
            if ($named !== $formula) {
                $called[$sheet][$coordinate] = $formula;
                $cell->setValueExplicit($named, DataType::TYPE_FORMULA);
            }
        }

        return $called;
    }

    public static function hasFormulas(Spreadsheet $workbook): bool
    {
        foreach (self::formulaCells($workbook) as $ignored) {
            return true;
        }

        return false;
    }

    /**
     * @return iterable<Cell>
     */
    private static function formulaCells(Spreadsheet $workbook): iterable
    {
        foreach ($workbook->getAllSheets() as $sheet) {
            foreach ($sheet->getCoordinates(false) as $coordinate) {
                $cell = $sheet->getCell($coordinate);
                if (DataType::TYPE_FORMULA === $cell->getDataType()) {
                    yield $cell;
                }
            }
        }
    }
}
