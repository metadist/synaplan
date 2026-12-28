<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

/**
 * One CSV file of the export: RFC 4180, UTF-8 with the mark Excel needs to
 * read umlauts, one header row.
 */
final class ProjectExportCsv
{
    private const BYTE_ORDER_MARK = "\u{FEFF}";

    /** @var resource */
    private $stream;

    private int $rows = 0;

    /**
     * @param list<string> $header
     */
    public function __construct(array $header)
    {
        $this->stream = ProjectExportSpool::temporary();
        ProjectExportSpool::put($this->stream, self::BYTE_ORDER_MARK);
        $this->put($header);
    }

    /**
     * @param list<string|null> $cells
     */
    public function row(array $cells): void
    {
        $this->put(array_map(self::cell(...), $cells));
        ++$this->rows;
    }

    public function isEmpty(): bool
    {
        return 0 === $this->rows;
    }

    /**
     * @return resource
     */
    public function stream()
    {
        return $this->stream;
    }

    /**
     * A spreadsheet runs a cell that starts like a formula. A title comes
     * from a person, a mail or a model, so such a cell gets an apostrophe in
     * front; a plain number stays a number. The same inside a cell: where the
     * system separates lists with a semicolon, as in German, a double click
     * makes a cell of its own out of what stands behind one.
     */
    private static function cell(?string $value): string
    {
        $value = (string) preg_replace('/(?<=[;\t\r\n])(?=[=+\-@＝＋－＠])/u', "'", mb_scrub((string) $value, 'UTF-8'));
        if (1 === preg_match('/^[=+\-@\t\r＝＋－＠]/u', $value) && 1 !== preg_match('/^[+-]?\d+(?:[.,]\d+)?$/D', $value)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * @param list<string> $cells
     */
    private function put(array $cells): void
    {
        if (false === fputcsv($this->stream, $cells, ',', '"', '', "\r\n")) {
            throw new \RuntimeException('Could not write a CSV row of the export');
        }
    }
}
