<?php

declare(strict_types=1);

namespace App\Service\File\Office;

use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Render\XlsxRenderer;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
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
