<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\Model\CellInsertion;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;

final class AddRowTool extends AbstractDocumentTool
{
    public function name(): string
    {
        return 'add_row';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Insert an empty row, shifting existing rows down.', [
            'sheet' => ['type' => 'string'],
            'row' => ['type' => 'integer'],
        ], ['sheet', 'row']);
    }

    public function appliesTo(): array
    {
        return [DocumentKind::XLSX];
    }

    public function execute(DocumentSession $session, array $input): DocumentToolResult
    {
        $book = $session->spreadsheet();
        $sheet = $book?->sheet((string) ($input['sheet'] ?? ''));
        if (null === $book || null === $sheet) {
            return DocumentToolResult::error('Unknown sheet', 'processing.documentStepUnknownSheet', ['sheet' => (string) ($input['sheet'] ?? '')]);
        }
        $row = (int) ($input['row'] ?? 0);
        if ($row < 1) {
            return DocumentToolResult::error('row must be >= 1', 'processing.documentStepInvalidRange');
        }
        try {
            $book->insert(CellInsertion::row($sheet->name, $row));
        } catch (SpreadsheetException) {
            return DocumentToolResult::error('There is no room for another row: the sheet is used up to its edge', 'processing.documentStepInvalidRange');
        }

        return DocumentToolResult::ok('Row inserted', 'processing.documentStepAddRow', ['row' => $row]);
    }
}
