<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\Model\CellInsertion;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;

final class AddColumnTool extends AbstractDocumentTool
{
    public function name(): string
    {
        return 'add_column';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Insert an empty column, shifting existing columns right.', [
            'sheet' => ['type' => 'string'],
            'column' => ['type' => 'string', 'description' => 'Column letter to insert at, e.g. D'],
        ], ['sheet', 'column']);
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
        $col = strtoupper(preg_replace('/[^A-Z]/', '', (string) ($input['column'] ?? '')) ?? '');
        if ('' === $col) {
            return DocumentToolResult::error('Invalid column', 'processing.documentStepInvalidRange');
        }
        try {
            $book->insert(CellInsertion::column($sheet->name, A1Helper::columnIndex($col)));
        } catch (SpreadsheetException) {
            return DocumentToolResult::error('There is no room for another column: the sheet is used up to its edge', 'processing.documentStepInvalidRange');
        }

        return DocumentToolResult::ok('Column inserted', 'processing.documentStepAddColumn', ['column' => $col]);
    }
}
