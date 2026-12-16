<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Service\File\Mail\LeftOut;

/**
 * Sender, date and subject of a read mail, from the head of the text PJ49
 * stores for it (`MailText`: one `Label: value` line per header, then an
 * empty line). Only that first block is read, so a body line never counts.
 * The parts the mail's text names as left out (its last block, `Left out:`)
 * come with it, each with the code of its reason.
 */
final class MailHead
{
    private const MAIL_TYPES = ['eml', 'msg'];
    private const MAX_VALUE = 300;
    private const LEFT_OUT = "Left out:\n";
    /** `×N` behind a line that stands for several parts. */
    private const REPEATS = '(?: ×(\d{1,6}))?';

    /**
     * @return array{from: ?string, date: ?string, subject: ?string, leftOut: list<array{name: string, reason: string, count: int}>}|null
     */
    public static function of(string $fileType, string $text): ?array
    {
        if (!\in_array(strtolower($fileType), self::MAIL_TYPES, true) || '' === $text) {
            return null;
        }
        $text = str_replace("\r\n", "\n", $text);
        $head = ['from' => null, 'date' => null, 'subject' => null];
        $block = explode("\n\n", $text, 2)[0];
        foreach (explode("\n", $block) as $line) {
            if (1 !== preg_match('/^(From|Date|Subject): (.+)$/', $line, $m)) {
                continue;
            }
            $key = strtolower($m[1]);
            $head[$key] ??= mb_substr(trim($m[2]), 0, self::MAX_VALUE);
        }

        if ([] === array_filter($head)) {
            return null;
        }

        return [...$head, 'leftOut' => self::leftOut($text)];
    }

    /**
     * The lines `- name (reason)` of the last block, `×N` counting repeats.
     *
     * @return list<array{name: string, reason: string, count: int}>
     */
    private static function leftOut(string $text): array
    {
        $at = strrpos($text, "\n\n".self::LEFT_OUT);
        $block = false === $at ? '' : substr($text, $at + 2 + \strlen(self::LEFT_OUT));
        if ('' === $block || str_contains($block, "\n\n")) {
            return [];
        }
        $known = '/^- (.+) \(('.LeftOut::reasonPattern().')\)'.self::REPEATS.'$/u';
        $out = [];
        foreach (explode("\n", $block) as $line) {
            if (1 !== preg_match($known, $line, $m) && 1 !== preg_match('/^- (.+) \((.+)\)'.self::REPEATS.'$/u', $line, $m)) {
                continue;
            }
            $code = LeftOut::codeOf($m[2]);
            if (null !== $code) {
                $out[] = ['name' => mb_substr($m[1], 0, self::MAX_VALUE), 'reason' => $code, 'count' => max(1, (int) ($m[3] ?? 1))];
            }
        }

        return $out;
    }
}
