<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\Model\CellModel;
use App\Service\Document\Model\FormulaText;

final class SetFormulaTool extends AbstractDocumentTool
{
    public function name(): string
    {
        return 'set_formula';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Set a formula on one cell. Use English function names and commas, such as =ROUND(B2*0.19,2).', [
            'sheet' => ['type' => 'string'],
            'address' => ['type' => 'string'],
            'formula' => ['type' => 'string'],
        ], ['sheet', 'address', 'formula']);
    }

    public function appliesTo(): array
    {
        return [DocumentKind::XLSX];
    }

    public function execute(DocumentSession $session, array $input): DocumentToolResult
    {
        $sheet = $session->spreadsheet()?->sheet((string) ($input['sheet'] ?? ''));
        if (null === $sheet) {
            return DocumentToolResult::error('Unknown sheet', 'processing.documentStepUnknownSheet', ['sheet' => (string) ($input['sheet'] ?? '')]);
        }
        $address = strtoupper((string) ($input['address'] ?? ''));
        if (null === A1Helper::split($address)) {
            return DocumentToolResult::error('Invalid address', 'processing.documentStepInvalidRange');
        }
        $problem = FormulaText::problem((string) ($input['formula'] ?? ''));
        if (null !== $problem) {
            return DocumentToolResult::error($problem, 'processing.documentStepInvalidCells');
        }
        $existing = $sheet->getCell($address);
        $sheet->setCell($address, new CellModel(
            null,
            'number',
            (string) ($input['formula'] ?? ''),
            $existing?->numberFormat,
            $existing?->style,
        ));

        return DocumentToolResult::ok('Formula set on '.$address, 'processing.documentStepSetFormula', ['address' => $address]);
    }
}
