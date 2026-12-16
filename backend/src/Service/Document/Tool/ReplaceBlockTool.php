<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\Model\WordBlock;

final class ReplaceBlockTool extends AbstractDocumentTool
{
    public function name(): string
    {
        return 'replace_block';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Replace the text or table rows of a Word block.', [
            'id' => ['type' => 'string'],
            'text' => ['type' => 'string'],
            'rows' => WordTableRows::SCHEMA,
        ], ['id']);
    }

    public function appliesTo(): array
    {
        return [DocumentKind::DOCX];
    }

    public function execute(DocumentSession $session, array $input): DocumentToolResult
    {
        $block = $session->word()?->findBlock((string) ($input['id'] ?? ''));
        if (null === $block) {
            return DocumentToolResult::error('Unknown block', 'processing.documentStepUnknownBlock');
        }
        $rows = WordTableRows::from($input['rows'] ?? null);
        if (WordBlock::TYPE_TABLE === $block->type && null === $rows) {
            return DocumentToolResult::error(WordTableRows::EXPECTED, 'processing.documentStepEmptyBlock');
        }
        if (in_array($block->type, [WordBlock::TYPE_HEADING, WordBlock::TYPE_PARAGRAPH], true) && !isset($input['text'])) {
            return DocumentToolResult::error('Nothing was changed: the new "text" is missing. Send it in the same call as the id.', 'processing.documentStepEmptyBlock');
        }
        if (isset($input['text'])) {
            $block->payload['text'] = (string) $input['text'];
        }
        if (null !== $rows) {
            $block->payload['rows'] = $rows;
        }

        return DocumentToolResult::ok('Block updated', 'processing.documentStepReplaceBlock', ['id' => $block->id]);
    }
}
