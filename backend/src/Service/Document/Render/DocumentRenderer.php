<?php

declare(strict_types=1);

namespace App\Service\Document\Render;

use App\Service\Document\DocumentKind;
use App\Service\Document\Model\DeckModel;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Model\WordModel;
use App\Service\File\Office\FormulaProcess;

final readonly class DocumentRenderer
{
    public function __construct(
        private XlsxRenderer $xlsxRenderer,
        private DocxRenderer $docxRenderer,
        private PptxRendererAdapter $pptxRendererAdapter,
        private FormulaProcess $formulas,
    ) {
    }

    public function render(SpreadsheetModel|WordModel|DeckModel $model, string $absolutePath): string
    {
        if ($model instanceof SpreadsheetModel) {
            if (!$model->needsCalculation() || !$this->withResults($model, $absolutePath)) {
                $this->xlsxRenderer->render($model, $absolutePath);
            }

            return DocumentKind::XLSX;
        }
        if ($model instanceof WordModel) {
            $this->docxRenderer->render($model, $absolutePath);

            return DocumentKind::DOCX;
        }
        $this->pptxRendererAdapter->render($model, $absolutePath);

        return DocumentKind::PPTX;
    }

    /**
     * @return bool false when nothing was written: the results are left to the program that opens the file
     *
     * @throws \RuntimeException when a formula is none for that program either; it takes such a file for damaged
     */
    private function withResults(SpreadsheetModel $model, string $absolutePath): bool
    {
        try {
            return $this->formulas->render($model, $absolutePath);
        } catch (\RuntimeException $e) {
            if ($model->hasBrokenFormula()) {
                throw $e;
            }

            return false;
        }
    }
}
