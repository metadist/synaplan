<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\Model\WordBlock;

final class ReadOutlineTool extends AbstractDocumentTool
{
    private const TEXT_CHARS = 120;

    /** Below {@see \App\Service\Tool\Execution\ToolLimits::RESULT_CHARS}, where a result is cut. */
    private const PART_CHARS = 11_000;

    /** Id, type and level of a block. */
    private const ENTRY_CHARS = 90;

    public function name(): string
    {
        return 'read_outline';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'List Word blocks (id, type, start of the text; a table with the number of each row). A long document comes in parts: call again with the "from" and "row" of "more".', [
            'from' => ['type' => 'integer', 'description' => 'Number of the first block to list, 0 if left out.'],
            'row' => ['type' => 'integer', 'description' => 'First row to show when that block is a table.'],
        ]);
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
        $from = max(0, (int) ($input['from'] ?? 0));
        $row = max(0, (int) ($input['row'] ?? 0));
        $outline = [];
        $left = self::PART_CHARS;
        foreach (array_slice($word->blocks, $from, null, true) as $number => $block) {
            $entry = ['id' => $block->id, 'type' => $block->type, 'level' => $block->payload['level'] ?? (WordBlock::TYPE_HEADING === $block->type ? 1 : null)];
            $left -= self::ENTRY_CHARS;
            $rows = $block->shownRows();
            if (null === $rows) {
                $entry['preview'] = mb_substr((string) ($block->payload['text'] ?? ''), 0, self::TEXT_CHARS);
                $left -= self::size($entry['preview']);
            } else {
                $shown = [];
                foreach (array_slice($rows, $row, null, true) as $index => $line) {
                    $left -= self::size($line);
                    if ($left < 0 && [] === $shown && [] !== $outline) {
                        return $this->part($outline, $number, $index);
                    }
                    if ($left < 0 && [] !== $shown) {
                        $outline[] = $entry + ['preview' => implode("\n", $shown)];

                        return $this->part($outline, $number, $index);
                    }
                    $shown[] = $line;
                }
                $entry['preview'] = implode("\n", $shown);
            }
            if ($left < 0 && [] !== $outline) {
                return $this->part($outline, $number, 0);
            }
            $outline[] = $entry;
            $row = 0;
        }

        return $this->part($outline, null, 0);
    }

    /**
     * @param list<array<string, mixed>> $outline
     */
    private function part(array $outline, ?int $nextBlock, int $nextRow): DocumentToolResult
    {
        if (null !== $nextBlock) {
            $outline[] = ['more' => ['from' => $nextBlock, 'row' => $nextRow]];
        }

        return DocumentToolResult::read(json_encode($outline, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'processing.documentStepReadOutline');
    }

    private static function size(string $text): int
    {
        return mb_strlen((string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
