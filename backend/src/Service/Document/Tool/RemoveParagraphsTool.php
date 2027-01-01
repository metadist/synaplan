<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\InFile\OfficeText;

final class RemoveParagraphsTool extends TextInFileTool
{
    public function name(): string
    {
        return 'remove_paragraphs';
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Take paragraphs or bullets out. A table cell stays and becomes empty, and a picture in the paragraph stays.', [
            'paragraphs' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Their numbers.'],
        ], ['paragraphs']);
    }

    protected function on(OfficeText $text, DocumentSession $session, array $input): DocumentToolResult
    {
        $raw = \is_array($input['paragraphs'] ?? null) ? $input['paragraphs'] : [$input['paragraphs'] ?? null];
        $numbers = array_map(static fn (mixed $one): ?int => self::number($text, $one), array_values($raw));
        if ([] === $numbers || \in_array(null, $numbers, true)) {
            return self::refused(self::UNKNOWN.' Nothing was changed.');
        }
        $kept = [];
        foreach (array_unique($numbers) as $number) {
            if (!$text->remove((int) $number)) {
                $kept[] = $number;
            }
        }
        $removed = \count(array_unique($numbers)) - \count($kept);
        $note = [] === $kept ? '' : sprintf('Not removed, because a table of contents or another field begins or ends there: %s', implode(', ', $kept));

        return 0 === $removed
            ? self::refused($note)
            : DocumentToolResult::ok(trim(sprintf('Removed %d %s. %s', $removed, 1 === $removed ? 'paragraph' : 'paragraphs', $note)), 'processing.documentStepDeleteBlock');
    }
}
