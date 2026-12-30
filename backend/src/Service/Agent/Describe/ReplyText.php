<?php

declare(strict_types=1);

namespace App\Service\Agent\Describe;

/** Texts out of a model's answer, cut to what a field takes. */
final class ReplyText
{
    /** One line; '' for anything that is no text. */
    public static function line(mixed $text, int $length): string
    {
        $line = is_string($text) ? trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $text)) : '';

        return mb_strlen($line) > $length ? rtrim(mb_substr($line, 0, $length - 1)).'…' : $line;
    }

    /**
     * @return list<string> no line twice and none that is empty
     */
    public static function lines(mixed $listed, int $most, int $length): array
    {
        $lines = [];
        foreach (is_array($listed) ? $listed : [] as $text) {
            $line = self::line($text, $length);
            if ('' !== $line && !in_array($line, $lines, true)) {
                $lines[] = $line;
            }
        }

        return array_slice($lines, 0, $most);
    }

    /** A text of several lines. */
    public static function block(mixed $text, int $length): string
    {
        return is_string($text) ? mb_substr(trim($text), 0, $length) : '';
    }
}
