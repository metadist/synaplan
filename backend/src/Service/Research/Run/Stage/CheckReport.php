<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Stage;

use App\Service\Research\Run\Ledger\PassageText;

/**
 * Applies a standard fact-check to a report. Only a supported statement
 * stays. A statement the check rejects is deleted, including when the
 * writer placed it under Not confirmed. That section keeps the gaps the
 * writer already named. The report ends with the count. A thorough run
 * may replace this with one writer revision; every other depth uses this
 * removal.
 */
final class CheckReport
{
    /** @var array<string, string> */
    private const HEADING = [
        'de' => 'Nicht bestätigt',
        'en' => 'Not confirmed',
        'es' => 'Sin confirmar',
        'fr' => 'Non confirmé',
        'tr' => 'Doğrulanmadı',
    ];

    /** @var array<string, string> */
    private const BACKED = [
        'de' => '%1$d von %2$d Aussagen sind durch eine Quelle belegt.',
        'en' => '%1$d of %2$d statements are backed by a source.',
        'es' => '%1$d de %2$d afirmaciones están respaldadas por una fuente.',
        'fr' => '%1$d affirmations sur %2$d s\'appuient sur une source.',
        'tr' => '%2$d ifadeden %1$d tanesi bir kaynakla destekleniyor.',
    ];

    /** @var array<string, string> */
    private const SOFTENED = [
        'de' => '%d wurden auf den Teil gekürzt, den eine Quelle belegt.',
        'en' => '%d were shortened to the part a source backs.',
        'es' => '%d se acortaron a la parte que respalda una fuente.',
        'fr' => '%d ont été réduites à la partie qu\'une source confirme.',
        'tr' => '%d tanesi bir kaynağın desteklediği kısma kısaltıldı.',
    ];

    /** @var array<string, string> */
    private const REMOVED = [
        'de' => '%d wurden entfernt, weil die Prüfung sie nicht in einer Quelle bestätigen konnte.',
        'en' => '%d were removed because the check could not confirm them in a source.',
        'es' => '%d se quitaron porque la revisión no pudo confirmarlas en una fuente.',
        'fr' => '%d ont été retirées, car la vérification n\'a pas pu les confirmer dans une source.',
        'tr' => '%d tanesi kaldırıldı, çünkü kontrol bunları bir kaynakta doğrulayamadı.',
    ];

    /** @var array<string, string> */
    private const SAME_PROVIDER = [
        'de' => 'In diesem Projekt gibt es nur eine Modellfamilie. Die Recherche behält nur Sätze, die ein Quellenauszug stützt. Für eine geprüfte Übersicht einen zweiten Anbieter hinzufügen.',
        'en' => 'This project has one model family. Research keeps only sentences a source quote supports. Add a second provider for a checked overview.',
        'es' => 'Este proyecto tiene una sola familia de modelos. La investigación conserva solo las frases que respalda una cita de la fuente. Añada un segundo proveedor para un resumen verificado.',
        'fr' => 'Ce projet n\'a qu\'une famille de modèles. La recherche ne garde que les phrases qu\'une citation de source confirme. Ajoutez un second fournisseur pour une synthèse vérifiée.',
        'tr' => 'Bu projede tek bir model ailesi var. Araştırma yalnızca bir kaynak alıntısının desteklediği cümleleri tutar. Kontrol edilmiş bir özet için ikinci bir sağlayıcı ekleyin.',
    ];

    private const EMPTY_LIST_ITEM = '/^\s*(?:[-*+•]|\d{1,3}[.)])\s*$/u';
    private const LIST_MARKER = '/^\s*(?:[-*+•]|\d{1,3}[.)])\s+/u';

    public static function notConfirmedTitle(string $language): string
    {
        return self::HEADING[$language] ?? self::HEADING['en'];
    }

    /**
     * The report without the writer's own Not confirmed section. What the
     * writer already marks as not confirmed is not checked again.
     */
    public static function withoutNotConfirmed(string $report): string
    {
        $lines = self::lines($report);
        $section = self::section($lines);
        if (null === $section) {
            return $report;
        }
        array_splice($lines, $section['start'], $section['end'] - $section['start']);

        return implode("\n", $lines);
    }

    /**
     * @param list<array{sentence: string, text: string}>                                                $dropped
     * @param array<string, string>                                                                      $verdicts statement id to verdict
     * @param list<array{id: string, sentence: string, bare: string, context: string, passages: string}> $asked
     * @param array{statements: int, supported: int, removed: int}                                       $counts
     */
    public static function apply(string $report, array $dropped, array $verdicts, array $asked, string $language, array $counts, bool $sameProvider): string
    {
        $listed = [];
        foreach ($dropped as $item) {
            $report = self::cut($report, $item['sentence']);
            $listed[] = $item['sentence'];
        }
        foreach ($asked as $item) {
            if ('supported' === ($verdicts[$item['id']] ?? 'unsupported')) {
                continue;
            }
            $report = self::cut($report, $item['sentence']);
            $listed[] = $item['sentence'];
        }

        $language = isset(self::HEADING[$language]) ? $language : 'en';

        return self::close(self::excise(self::tidy($report), $listed), $language, $counts, $sameProvider);
    }

    /**
     * Cited lines do not belong under Not confirmed. They move into the
     * body so the check can keep or delete them. A gap with no citation
     * stays where the writer put it.
     */
    public static function promoteCited(string $report): string
    {
        $lines = self::lines($report);
        $section = self::section($lines);
        if (null === $section) {
            return $report;
        }
        $claims = [];
        $kept = [];
        $rows = DraftSentences::tableRows($lines);
        for ($i = $section['start']; $i < $section['end']; ++$i) {
            $line = $lines[$i];
            if ($i !== $section['start'] && !isset($rows[$i]) && CitationMarks::cites($line)) {
                $claims[] = $line;
                continue;
            }
            $kept[] = $line;
        }
        if ([] === $claims) {
            return $report;
        }
        $before = array_slice($lines, 0, $section['start']);
        $after = array_slice($lines, $section['end']);

        return implode("\n", [...$before, ...$claims, '', ...$kept, ...$after]);
    }

    /**
     * Deletes a rejected statement wherever it still stands, including a
     * bullet under Not confirmed that dropped the citation. The same words
     * with other evidence are another statement and stay, and so does a gap
     * line that is not that statement.
     *
     * @param list<string> $sentences
     */
    public static function excise(string $report, array $sentences): string
    {
        $banned = [];
        foreach ($sentences as $sentence) {
            if ('' !== PassageText::normalise(DraftSentences::bare($sentence))) {
                $banned[DraftSentences::key($sentence)] = true;
                $banned[DraftSentences::key(DraftSentences::withoutMarkers($sentence))] = true;
            }
        }
        if ([] === $banned) {
            return $report;
        }
        $kept = [];
        foreach (self::lines($report) as $line) {
            $text = trim((string) preg_replace(self::LIST_MARKER, '', $line));
            if (isset($banned[DraftSentences::key($text)])) {
                continue;
            }
            $kept[] = $line;
        }

        return self::tidy(implode("\n", $kept));
    }

    /**
     * The Not confirmed section, heading included, or an empty string when
     * the report has none.
     */
    public static function notConfirmedBody(string $report): string
    {
        $lines = self::lines($report);
        $section = self::section($lines);
        if (null === $section) {
            return '';
        }

        $body = array_filter(
            array_slice($lines, $section['start'], $section['end'] - $section['start']),
            static fn (string $line): bool => !self::isClosing($line),
        );

        return implode("\n", $body);
    }

    /** A line that close() appended: the count or the same-provider sentence. */
    public static function isClosing(string $line): bool
    {
        $line = trim($line);
        if (in_array($line, self::SAME_PROVIDER, true)) {
            return true;
        }
        foreach (self::BACKED as $format) {
            $pattern = '/^'.str_replace(['%1\$d', '%2\$d'], '\d+', preg_quote($format, '/')).'/u';
            if (1 === preg_match($pattern, $line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Appends the count, and the same-provider sentence when it applies.
     * The report text itself is left as it is. Softened statements are
     * part of the supported count and are named so the reader knows the
     * text was shortened.
     *
     * @param array{statements: int, supported: int, removed: int} $counts
     */
    public static function close(string $report, string $language, array $counts, bool $sameProvider, int $softened = 0): string
    {
        $language = isset(self::HEADING[$language]) ? $language : 'en';
        $report = trim($report);
        if ($counts['statements'] > 0) {
            $report .= "\n\n".sprintf(self::BACKED[$language], $counts['supported'], $counts['statements']);
            if ($softened > 0) {
                $report .= ' '.sprintf(self::SOFTENED[$language], $softened);
            }
            if ($counts['removed'] > 0) {
                $report .= ' '.sprintf(self::REMOVED[$language], $counts['removed']);
            }
            if ($sameProvider) {
                $report .= "\n\n".self::SAME_PROVIDER[$language];
            }
        }

        return trim($report);
    }

    /**
     * Removes a statement where it stands: as a line of its own, else
     * between white space, else where it touches its neighbour, as in
     * "One. [e1]**Two. [e2]**" — but never out of a word or a number.
     */
    private static function cut(string $report, string $sentence): string
    {
        $quoted = preg_quote($sentence, '/');
        $patterns = [
            '/^[ \t]*'.$quoted.'[ \t]*(?:\r?\n|$)/mu',
            '/(?<!\S)'.$quoted.'(?!\S)[ \t]*/u',
            '/(?<![\p{L}\p{N}])(?<!\p{N}[.,])'.$quoted.'(?![\p{L}\p{N}])[ \t]*/u',
        ];
        foreach ($patterns as $pattern) {
            if (1 === preg_match($pattern, $report)) {
                return preg_replace($pattern, '', $report, 1) ?? $report;
            }
        }

        return $report;
    }

    /** Drops list markers, tables without rows and blank runs a removed sentence left behind. */
    private static function tidy(string $report): string
    {
        $lines = self::lines($report);
        $rows = DraftSentences::tableRows($lines);
        $kept = [];
        foreach ($lines as $index => $line) {
            $line = rtrim($line);
            // The header of a table without rows, or the rule line under it.
            if (1 === preg_match(self::EMPTY_LIST_ITEM, $line) || self::headerOfEmptyTable($lines, $index, $rows) || self::headerOfEmptyTable($lines, $index - 1, $rows)) {
                continue;
            }
            $kept[] = $line;
        }

        return trim((string) preg_replace("/\n{3,}/u", "\n\n", implode("\n", $kept)));
    }

    /**
     * A table header whose rule line is followed by no row. A table may
     * leave out its outer pipes ("Song | Notes" over "--- | ---"); then
     * the pipe in the rule line tells it from a line of dashes. A row is
     * never a header, even with a dividing line right under it.
     *
     * @param list<string>     $lines
     * @param array<int, true> $rows  the lines that are table rows
     */
    private static function headerOfEmptyTable(array $lines, int $index, array $rows): bool
    {
        $header = $lines[$index] ?? '';
        $rule = trim($lines[$index + 1] ?? '');
        if ($index < 0 || isset($rows[$index]) || 1 !== preg_match(DraftSentences::TABLE_RULE, $rule)) {
            return false;
        }
        if (!DraftSentences::isTableRow($header) && !(str_contains($header, '|') && str_contains($rule, '|'))) {
            return false;
        }

        return !isset($rows[$index + 2]);
    }

    /**
     * The line range of the writer's Not confirmed section, heading
     * included. It ends at the next heading of the same or a higher level.
     *
     * @param list<string> $lines
     *
     * @return array{start: int, end: int}|null
     */
    private static function section(array $lines): ?array
    {
        foreach ($lines as $index => $line) {
            $level = self::headingLevel($line);
            if (null === $level) {
                continue;
            }
            $end = count($lines);
            for ($next = $index + 1; $next < count($lines); ++$next) {
                if (1 === preg_match('/^\s*(#{1,6})\s/u', $lines[$next], $hashes) && strlen($hashes[1]) <= $level) {
                    $end = $next;
                    break;
                }
            }

            return ['start' => $index, 'end' => $end];
        }

        return null;
    }

    /**
     * The level of a Not confirmed heading in any of the five languages,
     * or null. A bold line on its own counts as a heading below level six.
     */
    private static function headingLevel(string $line): ?int
    {
        $trimmed = trim($line);
        if (1 === preg_match('/^(#{1,6})\s+(.*)$/u', $trimmed, $match)) {
            $level = strlen($match[1]);
            $text = $match[2];
        } elseif (str_starts_with($trimmed, '**')) {
            $level = 7;
            $text = $trimmed;
        } else {
            return null;
        }
        $text = mb_strtolower(trim($text, " \t*_:"));
        foreach (self::HEADING as $title) {
            if (mb_strtolower($title) === $text) {
                return $level;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        return preg_split("/\r\n|\r|\n/u", $text) ?: [];
    }
}
