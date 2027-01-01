<?php

declare(strict_types=1);

namespace App\Service\Document\Import;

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
        $days = Date::CALENDAR_MAC_1904 === $book->getExcelCalendar() ? self::DAYS_TO_1904 : 0;
        foreach ($book->getAllSheets() as $worksheet) {
            $sheets[] = $this->sheetFrom($worksheet, $notes, $days);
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
    private function sheetFrom(Worksheet $worksheet, array &$notes, int $days): SheetModel
    {
        $cells = [];
        foreach ($worksheet->getRowIterator() as $row) {
            $cellIter = $row->getCellIterator();
            $cellIter->setIterateOnlyExistingCells(true);
            foreach ($cellIter as $cell) {
                $address = $cell->getCoordinate();
                $formula = $cell->isFormula() ? (string) $cell->getValue() : null;
                $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                if ($value instanceof RichText) {
                    $value = $value->getPlainText();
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
