<?php

declare(strict_types=1);

namespace App\Service\Document\Render;

use App\Service\Document\Model\WordBlock;
use App\Service\Document\Model\WordModel;
use App\Service\File\Office\DocxStyleSheet;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;

/**
 * Deterministic DOCX writer. Reuses {@see DocxStyleSheet} from A5.
 */
final class DocxRenderer
{
    public function render(WordModel $model, string $absolutePath): void
    {
        // Off by default: an "&" or "<" in the text would make the file unreadable.
        $escaping = Settings::isOutputEscapingEnabled();
        Settings::setOutputEscapingEnabled(true);
        try {
            $this->write($model, $absolutePath);
        } finally {
            Settings::setOutputEscapingEnabled($escaping);
        }
    }

    private function write(WordModel $model, string $absolutePath): void
    {
        $phpWord = new PhpWord();
        DocxStyleSheet::apply($phpWord);
        $section = $phpWord->addSection();

        foreach ($model->blocks as $block) {
            $this->writeBlock($section, $block);
        }

        $dir = dirname($absolutePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        IOFactory::createWriter($phpWord, 'Word2007')->save($absolutePath);
    }

    private function writeBlock(Section $section, WordBlock $block): void
    {
        $payload = $block->payload;
        match ($block->type) {
            WordBlock::TYPE_HEADING => $section->addTitle(
                (string) ($payload['text'] ?? ''),
                max(1, min(6, (int) ($payload['level'] ?? 1))),
            ),
            WordBlock::TYPE_PARAGRAPH => $this->writeParagraph($section, (string) ($payload['text'] ?? '')),
            WordBlock::TYPE_PAGE_BREAK => $section->addPageBreak(),
            WordBlock::TYPE_TOC => $section->addTOC(),
            WordBlock::TYPE_TABLE => $this->writeTable($section, $payload),
            WordBlock::TYPE_IMAGE => $this->writeImage($section, $payload),
            default => $section->addText((string) ($payload['text'] ?? '')),
        };
    }

    /** Word shows a line break only as an element of its own, in the text it is a space. */
    private function writeParagraph(Section $section, string $text): void
    {
        $lines = explode("\n", $text);
        if (1 === count($lines)) {
            $section->addText($text);

            return;
        }
        $run = $section->addTextRun();
        foreach ($lines as $i => $line) {
            if ($i > 0) {
                $run->addTextBreak();
            }
            $run->addText($line);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeTable(Section $section, array $payload): void
    {
        $rows = $payload['rows'] ?? [];
        if (!is_array($rows) || [] === $rows) {
            return;
        }
        $table = $section->addTable(DocxStyleSheet::TABLE_STYLE);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $table->addRow();
            foreach ($row as $cell) {
                $tableCell = $table->addCell(2000);
                foreach (explode("\n", (string) $cell) as $line) {
                    $tableCell->addText($line);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeImage(Section $section, array $payload): void
    {
        $path = $payload['path'] ?? null;
        if (!is_string($path) || !is_file($path)) {
            return;
        }
        $section->addImage($path, ['width' => 400]);
    }
}
