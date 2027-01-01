<?php

declare(strict_types=1);

namespace App\Service\File\Office;

use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Render\XlsxRenderer;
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
        (new XlsxRenderer())->render($model, $path, withResults: true);
    }

    /**
     * What the formulas of an .xlsx show now that they did not show before.
     * Both files are calculated: where this library and the program that wrote
     * the file do not agree, the result of that program stays.
     *
     * @return array<string, array<string, string|float|int|bool>> by sheet and address
     */
    public function changedResults(string $before, string $after): array
    {
        $old = $this->results($before);
        $changed = [];
        foreach ($this->results($after) as $sheet => $results) {
            foreach ($results as $address => $result) {
                if ($result !== ($old[$sheet][$address] ?? null)) {
                    $changed[$sheet][$address] = $result;
                }
            }
        }

        return $changed;
    }

    /** @return array<string, array<string, string|float|int|bool>> */
    private function results(string $path): array
    {
        $workbook = IOFactory::createReader(IOFactory::READER_XLSX)->load($path);
        $this->calculate($workbook);
        $results = [];
        foreach (self::formulaCells($workbook) as $cell) {
            $result = $cell->getOldCalculatedValue();
            // A function the library does not know: the program that opens the file may know it.
            if (\is_scalar($result) && '#NAME?' !== $result && $result !== $cell->getValue() && (!\is_float($result) || is_finite($result))) {
                $results[$cell->getWorksheet()->getTitle()][$cell->getCoordinate()] = $result;
            }
        }
        $workbook->disconnectWorksheets();

        return $results;
    }

    /**
     * Replaces the result that the file holds for a formula. It is no proof:
     * some programs store 0 for every formula and leave the calculation to the
     * program that opens the file.
     */
    public function calculate(Spreadsheet $workbook): void
    {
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
            $sheet->getCell($coordinate)->setCalculatedValue($result, false);
        }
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
