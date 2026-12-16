<?php

declare(strict_types=1);

namespace App\Service\Document\Import;

use App\Service\Document\Model\WordBlock;
use App\Service\Document\Model\WordModel;
use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\Element\Cell;
use PhpOffice\PhpWord\Element\PageBreak;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\TextBreak;
use PhpOffice\PhpWord\Element\Title;
use PhpOffice\PhpWord\IOFactory;

final class WordImporter
{
    /**
     * Best-effort DOCX import. The text and the tables are kept, the formatting
     * beyond headings and paragraphs is dropped.
     *
     * @return array{model: WordModel, report: ImportFidelityReport}
     */
    public function import(string $absolutePath): array
    {
        $phpWord = IOFactory::load($absolutePath);
        $blocks = [];
        $notes = ['Images, headers, footers and most styles are not imported.'];
        foreach ($phpWord->getSections() as $section) {
            $afterPageBreak = false;
            foreach ($section->getElements() as $element) {
                $block = $this->fromElement($element);
                // The reader hands over the paragraph that held the page break once more, empty.
                $isRest = $afterPageBreak && '' === ($block?->payload['text'] ?? null);
                $afterPageBreak = $element instanceof PageBreak;
                if (null !== $block && !$isRest) {
                    $blocks[] = $block;
                }
            }
        }

        return [
            'model' => new WordModel($blocks),
            'report' => ImportFidelityReport::lossy($notes),
        ];
    }

    private function fromElement(AbstractElement $element): ?WordBlock
    {
        if ($element instanceof Title) {
            return new WordBlock(uniqid('h_', true), WordBlock::TYPE_HEADING, [
                'text' => trim(self::textOf($element)),
                'level' => (int) $element->getDepth(),
            ]);
        }
        if ($element instanceof Table) {
            $rows = self::rowsOf($element);

            return [] === $rows ? null : new WordBlock(uniqid('t_', true), WordBlock::TYPE_TABLE, ['rows' => $rows]);
        }
        if ($element instanceof PageBreak) {
            return new WordBlock(uniqid('b_', true), WordBlock::TYPE_PAGE_BREAK);
        }
        if ($element instanceof TextBreak) {
            return null;
        }
        $text = trim(self::textOf($element), "\n");

        return '' !== $text || $element instanceof AbstractContainer
            ? new WordBlock(uniqid('p_', true), WordBlock::TYPE_PARAGRAPH, ['text' => $text])
            : null;
    }

    /**
     * One list of cell texts per row. A cell that spans columns is followed by
     * empty ones, so the cells after it stay in their column.
     *
     * @return list<list<string>>
     */
    private static function rowsOf(Table $table): array
    {
        $rows = [];
        foreach ($table->getRows() as $row) {
            $cells = [];
            foreach ($row->getCells() as $cell) {
                $cells[] = self::cellText($cell);
                for ($spanned = (int) $cell->getStyle()->getGridSpan(); $spanned > 1; --$spanned) {
                    $cells[] = '';
                }
            }
            if ([] !== $cells) {
                $rows[] = $cells;
            }
        }

        return $rows;
    }

    private static function cellText(Cell $cell): string
    {
        $lines = array_map(static fn (AbstractElement $element): string => trim(self::textOf($element)), array_values($cell->getElements()));

        return implode("\n", array_filter($lines, static fn (string $line): bool => '' !== $line));
    }

    /** The text of an element with everything in it: links, line breaks, a table inside a cell. */
    private static function textOf(AbstractElement $element): string
    {
        if ($element instanceof TextBreak) {
            return "\n";
        }
        if ($element instanceof Table) {
            return implode("\n", array_map(static fn (array $cells): string => implode(', ', $cells), self::rowsOf($element)));
        }
        if ($element instanceof AbstractContainer) {
            return implode('', array_map(self::textOf(...), $element->getElements()));
        }
        $text = method_exists($element, 'getText') ? $element->getText() : '';

        if ($text instanceof AbstractElement) {
            return self::textOf($text);
        }

        // The reader hands over "&" as "&amp;".
        return is_scalar($text) ? htmlspecialchars_decode((string) $text, ENT_QUOTES) : '';
    }
}
