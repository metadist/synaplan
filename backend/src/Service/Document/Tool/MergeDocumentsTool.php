<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\DocumentModelMerger;
use App\Service\Document\Import\DocumentImporter;

/**
 * True merge on the model (B7): append sheets / blocks / slides.
 */
final class MergeDocumentsTool extends AbstractDocumentTool
{
    public function __construct(
        private DocumentFileAccess $access,
        private DocumentImporter $importer,
        private DocumentModelMerger $merger,
    ) {
    }

    public function name(): string
    {
        return 'merge_documents';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Append other documents of the same type into this one.', [
            'fileIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
        ], ['fileIds']);
    }

    public function appliesTo(): array
    {
        return DocumentKind::ALL;
    }

    public function execute(DocumentSession $session, array $input): DocumentToolResult
    {
        $ids = $input['fileIds'] ?? [];
        if (!is_array($ids) || [] === $ids) {
            return DocumentToolResult::error('fileIds required', 'processing.documentStepInvalidCells');
        }
        $models = [];
        foreach ($ids as $id) {
            $fileId = is_scalar($id) ? (int) $id : 0;
            $file = $this->access->find($session, $fileId);
            $path = null !== $file ? $this->access->path($file) : null;
            $imported = null !== $file && null !== $path
                ? $this->importer->import($path, $file->getFileType() ?: pathinfo($file->getFileName(), PATHINFO_EXTENSION))
                : null;
            if (null === $imported) {
                return DocumentToolResult::error(sprintf('Nothing was merged: file %d is not available.', $fileId), 'processing.documentStepFailed', ['name' => $this->name()]);
            }
            $models[] = $imported['model'];
        }
        $added = 0;
        foreach ($models as $model) {
            $added += $this->merger->merge($session->model, $model);
        }

        return DocumentToolResult::ok(
            sprintf('Merged %d document(s)', $added),
            'processing.documentStepMerge',
            ['count' => $added],
        );
    }
}
