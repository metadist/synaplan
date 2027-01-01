<?php

declare(strict_types=1);

namespace App\Service\Document\Import;

use App\Service\Document\InFile\TableNames;
use App\Service\Document\Model\CellModel;
use App\Service\Document\Model\ChartModel;
use App\Service\Document\Model\SheetDate;
use App\Service\Document\Model\SheetModel;
use App\Service\Document\Model\SpreadsheetModel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class SpreadsheetImporter
{
    private const DAYS_TO_1904 = 1462;

    /**
     * @return array{model: SpreadsheetModel, report: ImportFidelityReport}
     */
    public function import(string $absolutePath): array
    {
        $reader = IOFactory::createReaderForFile($absolutePath);
        $reader->setIncludeCharts(true);
        $reader->setReadDataOnly(false);
        $book = $reader->load($absolutePath);
        $sheets = [];
        $isPlain = $reader instanceof Csv;
        $notes = $isPlain ? [] : ['Colours, borders, widths of columns, merged cells, pictures and charts are not kept.'];
        // Our model counts the days as a new file does; a few old ones from a Mac count from 1904.
        $tables = TableNames::of($absolutePath);
        $days = Date::CALENDAR_MAC_1904 === $book->getExcelCalendar() ? self::DAYS_TO_1904 : 0;
        foreach ($book->getAllSheets() as $worksheet) {
            $sheets[] = $this->sheetFrom($worksheet, $notes, $days, $tables);
        }
        $active = $book->getActiveSheet()->getTitle();
        $book->disconnectWorksheets();

        $lossy = [] !== $notes;

        return [
            'model' => new SpreadsheetModel($sheets, $active),
            'report' => $lossy ? ImportFidelityReport::lossy($notes) : ImportFidelityReport::lossless(),
        ];
    }

    /**
     * @param list<string> $notes
     */
    private function sheetFrom(Worksheet $worksheet, array &$notes, int $days, TableNames $tables): SheetModel
    {
        $cells = [];
        // Cell by cell: a look for the last row of a sheet does not make a million rows of it.
        foreach ($worksheet->getCoordinates() as $address) {
            $cell = $worksheet->getCell($address);
            $formula = $cell->isFormula() ? $tables->resolve((string) $cell->getValue(), $worksheet->getTitle(), $address) : null;
            $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
            if ($value instanceof RichText) {
                $value = $value->getPlainText();
            } elseif (!\is_scalar($value)) {
                // A picture can stand in a cell like a value.
                $value = null;
            }
            $type = is_float($value) || is_int($value) ? 'number' : (is_bool($value) ? 'bool' : 'string');
            $format = $cell->getStyle()->getNumberFormat()->getFormatCode();
            $cells[$address] = new CellModel(
                $days > 0 && (is_int($value) || is_float($value)) && SheetDate::isDay($format) ? $value + $days : $value,
                $type,
                $formula,
                'General' === $format ? null : $format,
            );
        }
        $charts = [];
        try {
            foreach ($worksheet->getChartCollection() as $i => $chart) {
                $title = $chart->getTitle()?->getCaption() ?? 'Chart';
                $titleText = is_array($title) ? implode(' ', $title) : (string) $title;
                $charts[] = new ChartModel('imported_'.$i, 'bar', $titleText);
            }
        } catch (\Throwable) {
            $notes[] = 'Some charts on "'.$worksheet->getTitle().'" could not be imported.';
        }

        return new SheetModel($worksheet->getTitle(), $cells, $charts);
    }
}
