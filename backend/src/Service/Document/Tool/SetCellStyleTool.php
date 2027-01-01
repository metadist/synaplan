<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\Model\CellModel;
use App\Service\Document\Model\StyleModel;

final class SetCellStyleTool extends AbstractDocumentTool
{
    private const ALIGN = ['left', 'center', 'right'];

    public function name(): string
    {
        return 'set_cell_style';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Set bold/italic/fill/color/align on a range. What is left out stays as it is.', [
            'sheet' => ['type' => 'string'],
            'range' => ['type' => 'string'],
            'bold' => ['type' => 'boolean'],
            'italic' => ['type' => 'boolean'],
            'fill' => ['type' => 'string', 'description' => 'Background, such as #FFF2CC'],
            'color' => ['type' => 'string', 'description' => 'Colour of the text, such as #C00000'],
            'align' => ['type' => 'string', 'enum' => self::ALIGN],
        ], ['sheet', 'range']);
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
        $addresses = A1Helper::expandRange((string) ($input['range'] ?? ''));
        if ([] === $addresses) {
            return DocumentToolResult::error('Invalid range', 'processing.documentStepInvalidRange');
        }
        foreach (['fill', 'color'] as $name) {
            if (isset($input[$name]) && (!is_string($input[$name]) || 1 !== preg_match('/^#?[0-9a-f]{6}$/i', $input[$name]))) {
                return DocumentToolResult::error($name.' must be a colour such as #FFF2CC', 'processing.documentStepInvalidRange');
            }
        }
        $align = is_string($input['align'] ?? null) ? strtolower($input['align']) : null;
        $style = new StyleModel(
            isset($input['bold']) ? (bool) $input['bold'] : null,
            isset($input['italic']) ? (bool) $input['italic'] : null,
            $input['fill'] ?? null,
            $input['color'] ?? null,
            in_array($align, self::ALIGN, true) ? $align : null,
        );
        foreach ($addresses as $address) {
            $existing = $sheet->getCell($address) ?? new CellModel();
            $sheet->setCell($address, new CellModel($existing->value, $existing->type, $existing->formula, $existing->numberFormat, $existing->style?->with($style) ?? $style));
        }

        return DocumentToolResult::ok('Style applied', 'processing.documentStepSetCellStyle', ['range' => (string) $input['range']]);
    }
}
