<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\InFile\OfficeText;

/** New paragraphs or bullets that look like one that is there. */
final class AddParagraphsTool extends TextInFileTool
{
    private const MAX_PARAGRAPHS = 200;

    public function name(): string
    {
        return 'add_paragraphs';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Add paragraphs or bullets next to an existing paragraph. They look like the paragraph named in "like", so a new heading takes the number of a heading and normal text the number of normal text. Not for a table or a table row: those need rebuild_document. Returns their numbers.', [
            'paragraph' => ['type' => 'integer', 'description' => 'Number of the paragraph they go next to. The end of the document is the last paragraph of Body, not one of a footer or a footnote.'],
            'texts' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'One entry for each new paragraph, plain text.'],
            'like' => ['type' => 'integer', 'description' => 'Number of the paragraph whose look they take, often the one they go next to.'],
            'place' => ['type' => 'string', 'enum' => OfficeText::PLACES, 'description' => 'after, before, or after_table: below the table the paragraph stands in, only in a Word file. Next to a table cell, after and before stay inside that cell; the empty cell beside it is filled with write_paragraphs.'],
        ], ['paragraph', 'texts', 'like', 'place']);
    }

    protected function on(OfficeText $text, DocumentSession $session, array $input): DocumentToolResult
    {
        $number = self::number($text, $input['paragraph'] ?? null);
        $like = self::number($text, $input['like'] ?? $input['paragraph'] ?? null);
        if (null === $number || null === $like) {
            return self::refused(self::UNKNOWN);
        }
        $place = $input['place'] ?? OfficeText::AFTER;
        if (!\in_array($place, OfficeText::PLACES, true)) {
            return self::refused('"place" is one of: '.implode(', ', OfficeText::PLACES).'. Nothing was changed.');
        }
        if (OfficeText::AFTER_TABLE === $place && DocumentKind::PPTX === $text->format()) {
            return self::refused('On a slide, text below a table needs a text box of its own, and that needs rebuild_document. Nothing was changed.');
        }
        $texts = self::texts($input['texts'] ?? null);
        if ([] === $texts || \count($texts) > self::MAX_PARAGRAPHS) {
            return self::refused(sprintf('"texts" needs 1 to %d paragraphs with text. Nothing was changed.', self::MAX_PARAGRAPHS));
        }
        if (self::isTable($texts)) {
            return self::refused('This would be a table written as text. A table needs rebuild_document. Nothing was changed.');
        }
        $empty = OfficeText::AFTER_TABLE === $place ? [] : $text->emptyBeside($number);
        $added = $text->add($number, $place, $texts, $like);

        return null === $added
            ? self::refused('That paragraph stands in no table. Nothing was changed.')
            : DocumentToolResult::ok(sprintf('Added %d %s, number %s', \count($added), 1 === \count($added) ? 'paragraph' : 'paragraphs', implode(', ', $added)).self::now($text, [$number, ...$added]).self::inTheSameCell($added, $number, $empty), 'processing.documentStepInsertBlock', ['type' => 'paragraph']);
    }

    /**
     * A price for "Oars" often belongs into the cell beside it and not below the word.
     *
     * @param list<int> $added
     * @param list<int> $empty cells of the same row without text
     */
    private static function inTheSameCell(array $added, int $number, array $empty): string
    {
        return [] === $empty ? '' : sprintf(
            "\nThis stands in the same cell as [%d], and the row has an empty cell: [%s]. If the text belongs there, take it out with remove_paragraphs (%s) and give it to the empty cell with write_paragraphs.",
            $number,
            implode('], [', $empty),
            implode(', ', $added),
        );
    }

    /**
     * Two or more lines with the same number of cells.
     *
     * @param list<string> $texts
     */
    private static function isTable(array $texts): bool
    {
        $cells = array_filter(array_map(static fn (string $line): int => preg_match_all('/(?<=\S)\s*\|\s*(?=\S)/u', $line) ?: 0, $texts));

        return \count($cells) > 1 && 1 === \count(array_unique($cells));
    }

    /** @return list<string> */
    private static function texts(mixed $raw): array
    {
        $texts = [];
        foreach (\is_array($raw) ? $raw : [$raw] as $entry) {
            foreach (\is_scalar($entry) ? preg_split('/\R/u', (string) $entry) ?: [] : [] as $line) {
                $line = trim(str_replace("\t", ' ', $line));
                if ('' !== $line) {
                    $texts[] = $line;
                }
            }
        }

        return $texts;
    }
}
