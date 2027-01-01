<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\InFile\OfficeText;

/** The way out when the change is not about text ({@see \App\Service\Document\DocumentEditCoordinator}). */
final class RebuildDocumentTool extends TextInFileTool
{
    public function name(): string
    {
        return 'rebuild_document';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Only when the change cannot be made with the other tools: a new table, table row, picture, chart or slide, another style or theme. The file is then built anew and loses its images, headers, footers and layout, so never use it for changes of text.', [
            'why' => ['type' => 'string', 'description' => 'What the other tools cannot do.'],
        ], ['why']);
    }

    protected function on(OfficeText $text, DocumentSession $session, array $input): DocumentToolResult
    {
        $session->needsRebuild = true;

        return DocumentToolResult::read('The file is built anew with every change asked for. Call no more tools and answer "ok".', 'processing.documentStepReadOutline');
    }
}
