<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * The plain-text body of an `.eml`, read in the charset the mail declares.
 *
 * Tika guesses the charset of a text part and gets short Latin-1 mails wrong
 * ("lдuft" for "läuft"), so the plain parts are decoded here. Only
 * `text/plain` parts that are not attachments are read; a mail inside the
 * mail is a file of its own. Without a plain part the caller keeps Tika's
 * text (HTML reduced by Tika). Depth and part count are bounded.
 */
final class PlainMailBody
{
    private const MAX_DEPTH = 8;
    private const MAX_PARTS = 200;
    public const MAX_BYTES = 32 * 1024 * 1024;

    public static function fromFile(string $absolutePath): ?string
    {
        $size = @filesize($absolutePath);
        if (false === $size || $size > self::MAX_BYTES) {
            return null;
        }
        $raw = @file_get_contents($absolutePath);

        return false === $raw ? null : self::read($raw);
    }

    public static function read(string $raw): ?string
    {
        $texts = [];
        $count = 0;
        self::walk(str_replace("\r\n", "\n", $raw), 0, $texts, $count);
        $texts = array_values(array_filter($texts, static fn (string $t): bool => '' !== trim($t)));

        return [] === $texts ? null : implode("\n\n", $texts);
    }

    /**
     * @param list<string> $texts
     */
    private static function walk(string $entity, int $depth, array &$texts, int &$count): void
    {
        if ($depth > self::MAX_DEPTH || ++$count > self::MAX_PARTS) {
            return;
        }

        [$head, $body] = self::split($entity);
        $headers = self::headers($head);
        $contentType = $headers['content-type'] ?? 'text/plain';
        $type = strtolower(trim(explode(';', $contentType)[0]));

        if (str_starts_with($type, 'multipart/')) {
            $boundary = self::param($contentType, 'boundary');
            if (null === $boundary || '' === $boundary) {
                return;
            }
            foreach (self::parts($body, $boundary) as $part) {
                if ('multipart/alternative' === $type) {
                    if ('text/plain' === self::typeOf($part)) {
                        self::walk($part, $depth + 1, $texts, $count);

                        return;
                    }
                    continue;
                }
                self::walk($part, $depth + 1, $texts, $count);
            }

            return;
        }

        if ('text/plain' !== $type || self::isAttachment($headers, $contentType)) {
            return;
        }

        $texts[] = self::decode($body, $headers, $contentType);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function split(string $entity): array
    {
        $at = strpos($entity, "\n\n");

        return false === $at ? [$entity, ''] : [substr($entity, 0, $at), substr($entity, $at + 2)];
    }

    /**
     * @return array<string, string>
     */
    private static function headers(string $head): array
    {
        $unfolded = (string) preg_replace("/\n[ \t]+/", ' ', $head);
        $headers = [];
        foreach (explode("\n", $unfolded) as $line) {
            $colon = strpos($line, ':');
            if (false === $colon || 0 === $colon) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $headers[$name] ??= trim(substr($line, $colon + 1));
        }

        return $headers;
    }

    private static function typeOf(string $part): string
    {
        $headers = self::headers(self::split($part)[0]);

        return strtolower(trim(explode(';', $headers['content-type'] ?? 'text/plain')[0]));
    }

    private static function param(string $header, string $name): ?string
    {
        if (1 !== preg_match('/;\s*'.preg_quote($name, '/').'\s*=\s*(?:"([^"]*)"|([^;\s]+))/i', $header, $m)) {
            return null;
        }

        return '' !== $m[1] ? $m[1] : ($m[2] ?? '');
    }

    /**
     * @param array<string, string> $headers
     */
    private static function isAttachment(array $headers, string $contentType): bool
    {
        $disposition = $headers['content-disposition'] ?? '';
        if (str_starts_with(strtolower(trim($disposition)), 'attachment')) {
            return true;
        }

        return 1 === preg_match('/;\s*(?:file)?name\*?\s*=/i', $disposition.';'.$contentType);
    }

    /**
     * @return list<string>
     */
    private static function parts(string $body, string $boundary): array
    {
        $pieces = explode("\n--".$boundary, "\n".$body);
        array_shift($pieces);
        $parts = [];
        foreach ($pieces as $piece) {
            if (str_starts_with($piece, '--')) {
                break;
            }
            $newline = strpos($piece, "\n");
            if (false !== $newline) {
                $parts[] = substr($piece, $newline + 1);
            }
        }

        return $parts;
    }

    /**
     * @param array<string, string> $headers
     */
    private static function decode(string $body, array $headers, string $contentType): string
    {
        $encoding = strtolower(trim($headers['content-transfer-encoding'] ?? ''));
        $bytes = match ($encoding) {
            'base64' => (string) base64_decode((string) preg_replace('/\s+/', '', $body), false),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };

        $text = self::toUtf8($bytes, strtolower(self::param($contentType, 'charset') ?? ''));
        $text = str_replace("\r\n", "\n", $text);

        if ('flowed' === strtolower(self::param($contentType, 'format') ?? '')) {
            $text = self::unflow($text, 'yes' === strtolower(self::param($contentType, 'delsp') ?? ''));
        }

        return $text;
    }

    private static function toUtf8(string $bytes, string $charset): string
    {
        if (\in_array($charset, ['', 'us-ascii', 'utf-8', 'utf8'], true)) {
            return mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        if (\in_array($charset, ['iso-8859-1', 'latin1', 'latin-1'], true)) {
            $charset = 'Windows-1252';
        }

        try {
            return mb_convert_encoding($bytes, 'UTF-8', $charset);
        } catch (\ValueError) {
            return mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
    }

    /**
     * RFC 3676: a line that ends in a space continues on the next line.
     */
    private static function unflow(string $text, bool $delsp): string
    {
        $out = '';
        foreach (explode("\n", $text) as $line) {
            if ('-- ' !== $line && str_ends_with($line, ' ')) {
                $out .= $delsp ? substr($line, 0, -1) : $line;
                continue;
            }
            $out .= $line."\n";
        }

        return rtrim($out, "\n");
    }
}
