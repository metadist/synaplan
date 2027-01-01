<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\Model\CellModel;
use App\Service\Document\Model\FormulaText;
use App\Service\Document\Model\SheetDate;

final class SetCellsTool extends AbstractDocumentTool
{
    public function name(): string
    {
        return 'set_cells';
    }

    public function declaration(): array
    {
        return $this->fn(
            $this->name(),
            'Set one or more cells. Each item is {address, value}. A value replaces what is in the cell, also a formula; a value that starts with = is a formula with English function names and commas, such as =ROUND(B2*0.19,2). Write numbers as numbers and days as 2027-01-31.',
            [
                'sheet' => ['type' => 'string'],
                'cells' => ['type' => 'array', 'items' => ['type' => 'object']],
            ],
            ['sheet', 'cells'],
        );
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
        $cells = $input['cells'] ?? [];
        if (!is_array($cells) || [] === $cells) {
            return DocumentToolResult::error('cells must be a non-empty array', 'processing.documentStepInvalidCells');
        }
        $new = [];
        foreach ($cells as $row) {
            if (!is_array($row) || !isset($row['address'])) {
                continue;
            }
            $address = strtoupper((string) $row['address']);
            if (null === A1Helper::split($address)) {
                return DocumentToolResult::error('Invalid address '.$address, 'processing.documentStepInvalidRange');
            }
            $value = $row['formula'] ?? $row['value'] ?? null;
            $value = \is_scalar($value) ? $value : null;
            $formula = \is_string($value) && str_starts_with($value, '=') && \strlen($value) > 1 ? $value : null;
            $problem = null === $formula ? null : FormulaText::problem($formula);
            if (null !== $problem) {
                return DocumentToolResult::error($address.': '.$problem.'. Nothing was changed.', 'processing.documentStepInvalidCells');
            }
            $existing = $sheet->getCell($address);
            $type = null === $formula ? self::typeOf($value, $row['type'] ?? null) : 'number';
            $format = $existing?->numberFormat ?? ('date' === $type ? 'yyyy-mm-dd' : null);
            $new[$address] = new CellModel(null === $formula ? $value : null, 'date' === $type ? 'string' : $type, $formula, $format, $existing?->style);
        }
        foreach ($new as $address => $cell) {
            $sheet->setCell($address, $cell);
        }
        $count = \count($new);

        return DocumentToolResult::ok(sprintf('Updated %d cells', $count), 'processing.documentStepSetCells', ['count' => $count]);
    }

    /** A model often sends a number as text. A number that starts with 0 is a code: 01069 is a town. */
    private static function typeOf(mixed $value, mixed $asked): string
    {
        $isNumber = \is_int($value) || \is_float($value)
            || (\is_string($value) && is_numeric(trim($value)) && ('string' !== $asked) && 1 !== preg_match('/^\s*[-+]?0\d/', $value));

        return match (true) {
            \is_bool($value) => 'bool',
            $isNumber => 'number',
            'date' === $asked && null !== SheetDate::number($value, 'yyyy-mm-dd') => 'date',
            default => 'string',
        };
    }
}
