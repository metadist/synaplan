<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\InFile\OfficeText;

/** Changes words in place. Everything else about them stays: bold, colour, size. */
final class ReplaceTextTool extends TextInFileTool
{
    private const NOT_FOUND = 'That text is not in the file. Nothing was changed. Copy it exactly as shown, from one paragraph, without its number.';
    private const ONE_LINE = '"search" and "replace" are text inside one paragraph: no line break and no tab. Use add_paragraphs for new lines. Nothing was changed.';

    public function name(): string
    {
        return 'replace_text';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Replace text everywhere in the file: also in tables, headers, footers and notes. The formatting stays. Upper and lower case count. To take words out, replace them with nothing. To change only one of several places, use write_paragraphs.', [
            'search' => ['type' => 'string', 'description' => 'The text as it stands in one paragraph. A tab or line break inside the paragraph cannot be part of it.'],
            'replace' => ['type' => 'string', 'description' => 'What stands there instead.'],
        ], ['search', 'replace']);
    }

    protected function on(OfficeText $text, DocumentSession $session, array $input): DocumentToolResult
    {
        $search = \is_string($input['search'] ?? null) ? $input['search'] : '';
        $with = \is_scalar($input['replace'] ?? null) ? (string) $input['replace'] : null;
        if ('' === $search || null === $with) {
            return self::refused('"search" and "replace" are both needed. Nothing was changed.');
        }
        if (1 === preg_match('/[\n\r\t]/', $search.$with)) {
            return self::refused(self::ONE_LINE);
        }
        $found = $text->replace($search, $with);

        $places = array_sum($found);

        return 0 === $places
            ? self::refused(self::NOT_FOUND)
            : DocumentToolResult::ok(sprintf('Replaced "%s" with "%s" in %d %s', $search, $with, $places, 1 === $places ? 'place' : 'places').self::now($text, array_keys($found)), 'processing.documentStepReplaceBlock');
    }
}
