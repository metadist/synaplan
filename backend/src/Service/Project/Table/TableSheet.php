<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

/**
 * One table read from the stored text of a file: its column names and every
 * row, each row with one cell per column.
 */
final readonly class TableSheet
{
    /**
     * @param string             $name    the sheet's name in a spreadsheet, empty for a plain table
     * @param list<string>       $columns
     * @param list<list<string>> $rows
     */
    public function __construct(
        public string $name,
        public array $columns,
        public array $rows,
    ) {
    }
}
