<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

use App\Entity\File;
use App\Service\File\ReadingNote;

/**
 * The server's count of the tables in one file, over the whole stored text.
 *
 * Used where a chat is handed a table: the project chat's search results,
 * the run's `read_document` and the files that come with a message. Who
 * may read the file is decided before, and so is whether the text is the
 * whole file.
 */
final readonly class TableFileCounts
{
    public const MAX_SHEETS = 5;

    /** File types kept as their own text, where separated text is a table. */
    private const SEPARATED = ['csv', 'tsv', 'tab', 'txt'];

    public function __construct(
        private TableTextReader $reader,
        private TableCounter $counter,
    ) {
    }

    /**
     * @param string|null $text the file's text when it was read from elsewhere than the stored text
     *
     * @return list<string> one counted table per sheet, each under a heading with the file's name
     */
    public function counted(File $file, ?string $text = null): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $file->getFileName()));

        $out = [];
        foreach (\array_slice($this->sheets($file, $text), 0, self::MAX_SHEETS) as $sheet) {
            $title = '### '.('' !== $name ? $name : 'File '.$file->getId()).('' !== $sheet->name ? ', sheet '.$sheet->name : '');
            $out[] = $title."\n".implode("\n", $this->counter->lines($sheet));
        }

        return $out;
    }

    /**
     * Every table in the file's text.
     *
     * @param string|null $text the file's text when it was read from elsewhere than the stored text
     *
     * @return list<TableSheet>
     */
    public function sheets(File $file, ?string $text = null): array
    {
        $name = trim($file->getFileName());
        $type = strtolower('' !== $file->getFileType() ? $file->getFileType() : pathinfo($name, \PATHINFO_EXTENSION));

        return $this->reader->sheets($text ?? $file->getFileText(), \in_array($type, self::SEPARATED, true));
    }

    /** Whether the text holds only part of its file: pages that were not read, or rows of a sheet that were cut. */
    public static function partly(string $text): bool
    {
        return ReadingNote::isPartial($text) || TableTextReader::isCut($text);
    }
}
