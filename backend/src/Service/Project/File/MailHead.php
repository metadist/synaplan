<?php

declare(strict_types=1);

namespace App\Service\Project\File;

/**
 * Sender, date and subject of a read mail, from the head of the text PJ49
 * stores for it (`MailText`: one `Label: value` line per header, then an
 * empty line). Only that first block is read, so a body line never counts.
 */
final class MailHead
{
    private const MAIL_TYPES = ['eml', 'msg'];
    private const MAX_VALUE = 300;

    /**
     * @return array{from: ?string, date: ?string, subject: ?string}|null
     */
    public static function of(string $fileType, string $text): ?array
    {
        if (!\in_array(strtolower($fileType), self::MAIL_TYPES, true) || '' === $text) {
            return null;
        }
        $head = ['from' => null, 'date' => null, 'subject' => null];
        $block = explode("\n\n", str_replace("\r\n", "\n", $text), 2)[0];
        foreach (explode("\n", $block) as $line) {
            if (1 !== preg_match('/^(From|Date|Subject): (.+)$/', $line, $m)) {
                continue;
            }
            $key = strtolower($m[1]);
            $head[$key] ??= mb_substr(trim($m[2]), 0, self::MAX_VALUE);
        }

        return [] === array_filter($head) ? null : $head;
    }
}
