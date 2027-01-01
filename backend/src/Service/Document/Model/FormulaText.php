<?php

declare(strict_types=1);

namespace App\Service\Document\Model;

use PhpOffice\PhpSpreadsheet\ReferenceHelper;

/** A formula as the text it is. Nothing here calculates it. */
final class FormulaText
{
    private const MAX_CHARS = 8_192;

    /** Stands for a text or a sheet name in quotes while a formula is checked. */
    private const QUOTED = '_';

    /** An operator with nothing behind it or nothing before it. An argument may be empty. */
    private const PART_MISSING = '~[-+*/^&=<>]\s*[*/^&,)]|[(,]\s*[*/^&]|[-+*/^&=<>,]\s*$~';

    /** `[1]Prices!B2` or `'[1]Price list'!B2`: a cell of another file, and the number says where in this one its name is. */
    private const OTHER_FILE = '/\'[^\']*\[[^\]]+\](?:[^\']|\'\')*\'!|(?<![\p{L}\p{N}._\\\\\]])\[\d+\][^!\s(),]*!/u';

    /** `Stock[Count]`. Our own model has no tables, so a file written from it has none. */
    private const TABLE = '/(?<![\p{L}\p{N}._\\\\!\]])[\p{L}_\\\\][\p{L}\p{N}._]*+\[/u';

    /**
     * A program that cannot read one formula takes the whole file for
     * damaged, so the model is told before the formula is in there.
     */
    public static function problem(string $formula): ?string
    {
        $bare = self::bare($formula);
        if ('' === trim($bare)) {
            return 'The formula is empty';
        }
        if (mb_strlen($formula) > self::MAX_CHARS) {
            return 'The formula is too long';
        }
        if (str_contains((string) preg_replace('/\{[^{}]*\}/', '', $bare), ';')) {
            return 'Separate the arguments of a formula with commas and use the English names of the functions, such as =ROUND(B2*0.19,2)';
        }
        if (1 === preg_match(self::TABLE, $bare)) {
            return 'Name the cells in a formula, such as =SUM(B2:B9), and not a table';
        }
        $isOpen = [];
        foreach (str_split($bare) as $sign) {
            if ('(' === $sign || '{' === $sign) {
                $isOpen[] = '(' === $sign ? ')' : '}';
            } elseif ((')' === $sign || '}' === $sign) && array_pop($isOpen) !== $sign) {
                return 'A bracket of the formula is missing';
            }
        }
        if ([] !== $isOpen || str_contains($bare, '"')) {
            return 'A bracket or a quotation mark of the formula is missing';
        }

        return 1 === preg_match(self::PART_MISSING, $bare) ? 'A part of the formula is missing' : null;
    }

    /** The same formula in another cell: what it names without a $ moves with it. */
    public static function at(string $formula, int $columns, int $rows): string
    {
        $moved = ReferenceHelper::getInstance()->updateFormulaReferences('='.ltrim($formula, '='), 'A1', $columns, $rows);

        return str_starts_with($formula, '=') ? $moved : substr($moved, 1);
    }

    /** Whether it calls something a file written from our own model does not have: another file, or a table. */
    public static function callsWhatIsNotKept(string $formula): bool
    {
        return 1 === preg_match(self::OTHER_FILE, (string) preg_replace('/"(?:[^"]|"")*"/', self::QUOTED, $formula)) || 1 === preg_match(self::TABLE, self::bare($formula));
    }

    private static function bare(string $formula): string
    {
        return (string) preg_replace('/"(?:[^"]|"")*"|\'(?:[^\']|\'\')*\'/', self::QUOTED, ltrim($formula, '= '));
    }
}
