<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\InFile\OfficeText;

/** Gives paragraphs a new text, many in one call: to rewrite, shorten or translate. */
final class WriteParagraphsTool extends TextInFileTool
{
    private const MAX_PARAGRAPHS = 200;

    public function name(): string
    {
        return 'write_paragraphs';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Give paragraphs a new text, as many as you like in one call: to rewrite, shorten or translate them. Words that stay keep their formatting. For one word or number in several places replace_text is shorter.', [
            'paragraphs' => [
                'type' => 'array',
                'description' => 'The paragraphs that change, each with its whole new text.',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'number' => ['type' => 'integer', 'description' => 'Number of the paragraph.'],
                        'text' => ['type' => 'string', 'description' => 'Its whole text from now on, without the number. Tabs and line breaks in it stay where they are.'],
                    ],
                    'required' => ['number', 'text'],
                ],
            ],
        ], ['paragraphs']);
    }

    protected function on(OfficeText $text, DocumentSession $session, array $input): DocumentToolResult
    {
        $entries = \is_array($input['paragraphs'] ?? null) ? array_values($input['paragraphs']) : [];
        if ([] === $entries || \count($entries) > self::MAX_PARAGRAPHS) {
            return self::refused(sprintf('"paragraphs" needs 1 to %d entries with "number" and "text". Nothing was changed.', self::MAX_PARAGRAPHS));
        }
        $written = 0;
        $unknown = [];
        $kept = [];
        $long = [];
        foreach ($entries as $entry) {
            $number = \is_array($entry) ? self::number($text, $entry['number'] ?? null) : null;
            $new = \is_array($entry) && \is_scalar($entry['text'] ?? null) ? trim((string) $entry['text'], "\r\n") : '';
            if (null !== $number && '' !== trim($new)) {
                $new = self::betweenTheBreaksOf($text->text($number), $new);
            }
            if (null === $number || '' === trim($new)) {
                $unknown[] = \is_array($entry) && \is_scalar($entry['number'] ?? null) ? (string) $entry['number'] : '?';
            } elseif (mb_strlen($text->text($number)) > self::WHOLE_CHARS) {
                $long[] = $number;
            } elseif ($text->write($number, $new)) {
                ++$written;
            } else {
                $kept[] = $number;
            }
        }
        $notes = [
            [] === $unknown ? '' : sprintf('Not changed, no such paragraph or no text (remove_paragraphs takes one out): %s.', implode(', ', $unknown)),
            [] === $kept ? '' : sprintf('Not changed, because a tab, line break or page number in them would move: %s. Use replace_text for the words between them.', implode(', ', $kept)),
            [] === $long ? '' : sprintf('Not changed, too long to be written anew as a whole: %s. Use replace_text for the words that change.', implode(', ', $long)),
        ];

        return 0 === $written
            ? self::refused(trim(implode(' ', $notes)))
            : DocumentToolResult::ok(trim(sprintf('%d %s written. %s', $written, 1 === $written ? 'paragraph' : 'paragraphs', trim(implode(' ', $notes)))), 'processing.documentStepReplaceBlock');
    }

    /** Line breaks before and behind the words belong to the file. Models add some, or leave them out. */
    private static function betweenTheBreaksOf(string $old, string $new): string
    {
        $words = trim($old, "\n");

        return '' === $words ? $new : substr($old, 0, strspn($old, "\n")).$new.substr($old, \strlen(rtrim($old, "\n")));
    }
}
