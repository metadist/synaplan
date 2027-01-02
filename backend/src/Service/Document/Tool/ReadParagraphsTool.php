<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Service\Document\InFile\OfficeText;

/** The paragraphs of the file, each with the number the other tools take. */
final class ReadParagraphsTool extends TextInFileTool
{
    public const NAME = 'read_paragraphs';

    /** Below {@see \App\Service\Tool\Execution\ToolLimits::RESULT_CHARS}, where a result is cut. */
    private const PART_CHARS = 11_000;

    public function name(): string
    {
        return self::NAME;
    }

    public function declaration(): array
    {
        return $this->fn($this->name(), 'Show the paragraphs of the file with their numbers. A long file comes in parts: call again with the "from" named at the end. "empty" stands at a cell or a title without text; write_paragraphs fills it.', [
            'from' => ['type' => 'integer', 'description' => 'Line to start at, 0 for the beginning.'],
        ], ['from']);
    }

    /**
     * "[5 Heading1] Delivery", the cells of a table row next to each other.
     *
     * @param int $from  the line to start at
     * @param int $chars how much is shown
     */
    public static function show(OfficeText $text, int $from, int $chars): string
    {
        $shown = '';
        $area = null;
        $row = 0;
        $lines = self::pieces($text->lines());
        foreach (\array_slice($lines, $from, null, true) as $index => $line) {
            $entry = rtrim(sprintf('[%d%s%s] %s', $line['number'], '' === $line['look'] ? '' : ' '.$line['look'], $line['piece'], $line['text']), ' ');
            $entry = match (true) {
                $area !== $line['area'] => ('' === $shown ? '' : "\n\n").'## '.$line['area']."\n".$entry,
                0 !== $line['row'] && $row === $line['row'] => ' | '.$entry,
                default => "\n".$entry,
            };
            if ('' !== $shown && mb_strlen($shown) + mb_strlen($entry) > $chars) {
                return sprintf("%s\n\n(%d of %d lines shown; read_paragraphs from %d shows the next ones)", $shown, $index - $from, \count($lines), $index);
            }
            $shown .= $entry;
            [$area, $row] = [$line['area'], $line['row']];
        }

        return '' === $shown ? '(no more text)' : $shown;
    }

    /**
     * A paragraph too long for one answer takes several lines.
     *
     * @param list<array{number: int, area: string, look: string, row: int, text: string}> $lines
     *
     * @return list<array{number: int, area: string, look: string, row: int, text: string, piece: string}>
     */
    private static function pieces(array $lines): array
    {
        $shown = [];
        foreach ($lines as $line) {
            $pieces = mb_strlen($line['text']) > self::WHOLE_CHARS ? mb_str_split($line['text'], self::WHOLE_CHARS) : [$line['text']];
            foreach ($pieces as $index => $piece) {
                $note = match (true) {
                    1 < \count($pieces) => sprintf(', piece %d of %d, change it with replace_text', $index + 1, \count($pieces)),
                    '' === trim($piece) => ', empty',
                    default => '',
                };
                $shown[] = ['text' => '' === trim($piece) ? '' : $piece, 'piece' => $note] + $line;
            }
        }

        return $shown;
    }

    protected function on(OfficeText $text, DocumentSession $session, array $input): DocumentToolResult
    {
        return DocumentToolResult::read(self::show($text, max(0, (int) ($input['from'] ?? 0)), self::PART_CHARS), 'processing.documentStepReadOutline');
    }
}
