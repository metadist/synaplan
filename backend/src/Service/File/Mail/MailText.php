<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * The text a mail file is searched and read by: the headers a person would
 * look at, the body, then what became a file and what was left out, and why.
 */
final class MailText
{
    /**
     * @param list<array{0: string, 1: string}> $headers
     * @param list<string>                      $attachments
     * @param list<LeftOut>                     $leftOut
     */
    public static function render(array $headers, string $body, array $attachments = [], array $leftOut = []): string
    {
        $blocks = [];
        $lines = [];
        foreach ($headers as [$label, $value]) {
            $lines[] = $label.': '.self::oneLine($value);
        }
        if ([] !== $lines) {
            $blocks[] = implode("\n", $lines);
        }

        $body = self::ownTitlesOnly(self::normalize($body));
        if ('' !== $body) {
            $blocks[] = $body;
        }
        if ([] !== $attachments) {
            $blocks[] = "Attachments:\n".implode("\n", array_map(static fn (string $n): string => '- '.self::oneLine($n), $attachments));
        }
        if ([] !== $leftOut) {
            $blocks[] = "Left out:\n".implode("\n", self::leftOutLines($leftOut));
        }

        return implode("\n\n", $blocks);
    }

    /**
     * One line per name and reason; repeats (eleven logos) are counted.
     *
     * @param list<LeftOut> $leftOut
     *
     * @return list<string>
     */
    private static function leftOutLines(array $leftOut): array
    {
        $counts = [];
        foreach ($leftOut as $part) {
            $line = '- '.self::oneLine($part->name).' ('.$part->reason.')';
            $counts[$line] = ($counts[$line] ?? 0) + 1;
        }

        $lines = [];
        foreach ($counts as $line => $count) {
            $lines[] = 1 === $count ? $line : $line.' ×'.$count;
        }

        return $lines;
    }

    /**
     * A body line that reads like the title of a closing block is indented
     * by one space. So only the blocks this class writes start with
     * `Attachments:` or `Left out:`, and a mail cannot claim in its own
     * words what was stored or left out.
     */
    private static function ownTitlesOnly(string $body): string
    {
        return (string) preg_replace('/^(?=(?:Attachments|Left out):$)/m', ' ', $body);
    }

    private static function oneLine(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * Unix line ends, no trailing spaces, at most one empty line in a row.
     */
    private static function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[ \t\x{00A0}]+$/mu', '', $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }
}
