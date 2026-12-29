<?php

declare(strict_types=1);

namespace App\Service\Tool;

/**
 * Drops secrets from stored approval arguments and previews (C6).
 *
 * Keys that name a secret are dropped. Values are only masked when they LOOK
 * like a credential (an HTTP auth scheme or a long opaque token) — a plain
 * sentence that merely mentions "password" is legitimate user content.
 */
final readonly class ApprovalArgsRedactor
{
    public const MASK = '[redacted]';
    /** Ends the title at the start of a preview. */
    public const TITLE_END = ' — ';

    private const SENSITIVE_KEY = '/token|secret|password|passwd|authorization|credential|api[_-]?key/i';
    private const AUTH_SCHEME_VALUE = '/^\s*(bearer|basic|token|apikey)\s+\S+/i';
    private const OPAQUE_TOKEN_VALUE = '/^[A-Za-z0-9_\-.=\/+]{32,}$/';
    /** A long name without spaces that ends in a file extension is a file, not a token. */
    private const FILE_NAME_VALUE = '/^[^\/]+\.[A-Za-z][A-Za-z0-9]{1,4}$/';

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function redact(array $args): array
    {
        $out = [];
        foreach ($args as $key => $value) {
            $name = (string) $key;
            if (1 === preg_match(self::SENSITIVE_KEY, $name)) {
                continue;
            }
            if (is_array($value)) {
                $out[$name] = $this->redact($value);
                continue;
            }
            $out[$name] = is_string($value) && $this->looksLikeCredential($value) ? self::MASK : $value;
        }

        return $out;
    }

    private function looksLikeCredential(string $value): bool
    {
        return 1 === preg_match(self::AUTH_SCHEME_VALUE, $value)
            || (1 === preg_match(self::OPAQUE_TOKEN_VALUE, $value) && 1 !== preg_match(self::FILE_NAME_VALUE, $value));
    }

    /**
     * @param array<string, mixed> $args
     */
    public function preview(string $title, array $args): string
    {
        $parts = [];
        $redacted = $this->redact($args);
        foreach ($redacted as $key => $value) {
            // A file the person sees by name needs no internal number next to it.
            if (('file_id' === $key && self::shows($redacted['file'] ?? null)) || ('file_ids' === $key && self::shows($redacted['files'] ?? null))) {
                continue;
            }
            if (is_scalar($value) || null === $value) {
                $parts[] = $key.': '.(string) $value;
            } elseif (is_array($value) && array_is_list($value) && [] !== $value && [] === array_filter($value, static fn (mixed $item): bool => !is_scalar($item))) {
                // A list such as the recipients of a mail is what the person approves; it must show.
                $parts[] = $key.': '.implode(', ', array_map(static fn (int|float|string|bool $item): string => (string) $item, $value));
            }
        }
        $summary = implode(', ', array_slice($parts, 0, 6));
        if ('' === $summary) {
            return $title;
        }

        return $title.self::TITLE_END.$summary;
    }

    /**
     * The title of a stored preview, and what stands behind it.
     *
     * @return array{string, string}
     */
    public static function parts(string $preview): array
    {
        $parts = explode(self::TITLE_END, $preview, 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    /**
     * Whether the preview names the file itself: a name that was masked, or a
     * value that is not a name, leaves the number as the only thing that says
     * which file the person approves.
     */
    private static function shows(mixed $name): bool
    {
        $names = is_array($name) ? $name : [$name];
        if ([] === $names) {
            return false;
        }
        foreach ($names as $one) {
            if (!is_string($one) || '' === trim($one) || self::MASK === $one) {
                return false;
            }
        }

        return true;
    }
}
