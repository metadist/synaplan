<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\Model\WordBlock;

final class InsertBlockTool extends AbstractDocumentTool
{
    public function name(): string
    {
        return 'insert_block';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Insert a Word block with its whole content. Send all blocks you add in one turn, in reading order. Types: heading, paragraph, table, toc, pagebreak. Use insert_image for an image. afterId puts it after that block, atStart puts it first; with neither it goes to the end.', [
            'type' => ['type' => 'string'],
            'text' => ['type' => 'string', 'description' => 'The whole text of a heading or paragraph. "" for every other type.'],
            'level' => ['type' => 'integer'],
            'afterId' => ['type' => 'string'],
            'atStart' => ['type' => 'boolean'],
            'rows' => WordTableRows::SCHEMA,
        ], ['type', 'text']);
    }

    public function appliesTo(): array
    {
        return [DocumentKind::DOCX];
    }

    public function execute(DocumentSession $session, array $input): DocumentToolResult
    {
        $word = $session->word();
        if (null === $word) {
            return DocumentToolResult::error('Not a Word document', 'processing.documentStepWrongKind');
        }
        $type = (string) ($input['type'] ?? WordBlock::TYPE_PARAGRAPH);
        if (WordBlock::TYPE_IMAGE === $type) {
            return DocumentToolResult::error('Nothing was changed: use insert_image for an image.', 'processing.documentStepEmptyBlock');
        }
        $rows = WordTableRows::from($input['rows'] ?? null);
        if (WordBlock::TYPE_TABLE === $type && null === $rows) {
            return DocumentToolResult::error(WordTableRows::EXPECTED, 'processing.documentStepEmptyBlock');
        }
        if (self::lacksText($type, isset($input['text']) ? (string) $input['text'] : null)) {
            return DocumentToolResult::error(sprintf('Nothing was changed: the text is missing. Send it in the same call, for example {"type":"%s","text":"Offer for ACME"}.', $type), 'processing.documentStepEmptyBlock');
        }
        $block = new WordBlock(uniqid('blk_', true), $type, [
            'text' => (string) ($input['text'] ?? ''),
            'level' => (int) ($input['level'] ?? 1),
            'rows' => $rows ?? [],
        ]);
        $after = isset($input['afterId']) ? (string) $input['afterId'] : '';
        if ('' === $after && true === ($input['atStart'] ?? false)) {
            array_unshift($word->blocks, $block);
        } elseif ('' === $after) {
            $word->blocks[] = $block;
        } else {
            $idx = $word->findBlockIndex($after);
            if (null === $idx) {
                return DocumentToolResult::error('Unknown block', 'processing.documentStepUnknownBlock');
            }
            array_splice($word->blocks, $idx + 1, 0, [$block]);
        }

        return DocumentToolResult::ok('Block added: '.$block->id, 'processing.documentStepInsertBlock', ['type' => $type]);
    }

    /** An empty paragraph sent on purpose is a blank line, an empty heading is never meant. */
    private static function lacksText(string $type, ?string $text): bool
    {
        return match ($type) {
            WordBlock::TYPE_HEADING => '' === trim($text ?? ''),
            WordBlock::TYPE_PARAGRAPH => null === $text,
            default => false,
        };
    }
}
