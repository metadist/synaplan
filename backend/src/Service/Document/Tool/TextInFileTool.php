<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\DocumentKind;
use App\Service\Document\InFile\OfficeText;

/**
 * A tool that changes the text of an uploaded Word or PowerPoint file in the
 * file itself. Every argument is required: for one they may leave out, models
 * send null, and some providers refuse the whole answer then.
 */
abstract class TextInFileTool extends AbstractDocumentTool
{
    protected const UNKNOWN = 'There is no paragraph with that number. Call read_paragraphs to see them.';

    /** A longer paragraph is shown in pieces, and cannot be written anew as a whole. */
    protected const WHOLE_CHARS = 8_000;
    private const SHOWN_LINES = 20;
    private const SHOWN_CHARS = 240;
    private const WRONG_FILE = 'This tool is for a Word or PowerPoint file that is open as text.';

    final public function appliesTo(): array
    {
        return [DocumentKind::TEXT_IN_FILE];
    }

    final public function execute(DocumentSession $session, array $input): DocumentToolResult
    {
        return null === $session->text ? self::refused(self::WRONG_FILE) : $this->on($session->text, $session, $input);
    }

    /** @param array<string, mixed> $input */
    abstract protected function on(OfficeText $text, DocumentSession $session, array $input): DocumentToolResult;

    final protected static function refused(string $message): DocumentToolResult
    {
        return DocumentToolResult::error($message, 'processing.documentStepFailed', ['name' => 'text']);
    }

    /**
     * How the changed places read now, for the model to check: a word that is
     * there twice, or a sentence that went into a footnote.
     *
     * @param list<int> $numbers
     */
    final protected static function now(OfficeText $text, array $numbers): string
    {
        $lines = array_filter($text->lines(), static fn (array $line): bool => \in_array($line['number'], $numbers, true));
        $shown = array_map(
            static fn (array $line): string => sprintf('%s [%d]: %s', $line['area'], $line['number'], mb_strimwidth($line['text'], 0, self::SHOWN_CHARS, '…')),
            \array_slice($lines, 0, self::SHOWN_LINES),
        );

        return [] === $shown ? '' : "\nIt reads now:\n".implode("\n", $shown).(\count($lines) > self::SHOWN_LINES ? "\n…" : '');
    }

    /** The number of a paragraph that is there, or null. */
    final protected static function number(OfficeText $text, mixed $raw): ?int
    {
        return is_numeric($raw) && $text->has((int) $raw) ? (int) $raw : null;
    }
}
