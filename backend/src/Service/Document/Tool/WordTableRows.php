<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

/**
 * The `rows` of a Word table as a model sends them. A table the writer would
 * draw nothing for, or not all of, is an error that shows the form, and the
 * model repeats the step.
 */
final class WordTableRows
{
    public const string EXPECTED = 'Nothing was changed: a table needs "rows", a list of rows that are each a list of cell texts, for example [["Item","Price"],["Consulting","800"]]. Call the tool again with every row filled in.';

    public const array SCHEMA = [
        'type' => 'array',
        'description' => 'Tables only: every row, header first, each a list of cell texts, for example [["Item","Price"],["Consulting","800"]].',
        'items' => ['type' => 'array', 'items' => ['type' => 'string']],
    ];

    /**
     * @return list<list<string>>|null null when no table can be drawn from it
     */
    public static function from(mixed $rows): ?array
    {
        if (!is_array($rows)) {
            return null;
        }
        $table = [];
        foreach ($rows as $row) {
            if (null === $row || [] === $row) {
                continue;
            }
            if (!is_array($row)) {
                return null;
            }
            $cells = [];
            foreach ($row as $cell) {
                if (null !== $cell && !is_scalar($cell)) {
                    return null;
                }
                $cells[] = (string) $cell;
            }
            $table[] = $cells;
        }

        return [] === $table ? null : $table;
    }
}
