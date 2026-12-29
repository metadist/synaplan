<?php

declare(strict_types=1);

namespace App\Service\Tool;

/**
 * Masks secrets in what a person sees of a call: the approval card, its
 * preview and a step's details. The call itself never runs with this copy
 * ({@see ApprovalArgs}).
 *
 * A field whose name says it holds a secret is masked, whatever is in it.
 * Any other value is masked only when it LOOKS like a credential (an HTTP
 * auth scheme with its token, or a long opaque token). A sentence that
 * mentions "password", a long word, a path or an identifier is what the
 * person approves, so it shows.
 */
final readonly class ApprovalArgsRedactor
{
    public const MASK = '[redacted]';
    /** Ends the title at the start of a preview. */
    public const TITLE_END = ' — ';
    /** A shorter value could be part of any word, so a result keeps it. */
    private const MIN_HIDDEN_CHARS = 8;

    private const SENSITIVE_KEY = '/token|secret|password|passwd|authorization|credential|api[_-]?key/i';
    private const AUTH_SCHEME_VALUE = '/^\s*(?:bearer|basic|token|apikey)\s+\S+/i';
    /** "Token erneuern", "Basic Paket buchen": a subject, not a scheme with its token. */
    private const WORDS_AFTER_SCHEME = '/^\s*(?i:basic|token)\s+\p{Lu}?\p{Ll}+\p{P}?(?=\s|$)/u';
    private const OPAQUE_TOKEN_VALUE = '/^[A-Za-z0-9_\-.=\/+]{32,}$/';
    /** A long name or path without spaces that ends in a file extension is a file, not a token. */
    private const FILE_VALUE = '/^.+\.[A-Za-z][A-Za-z0-9]{1,4}$/';
    /** Words and short numbers, joined by punctuation or alone: `Rechtsschutzversicherung`, `/Reports/2026/Q4`. */
    private const READABLE_VALUE = '/^(?=.*\p{L}{2})[\p{P}=+]*(?:(?:(?:\p{Lu}?\p{Ll}+|\p{Lu}{1,15})\d{0,4}|\d{1,8})(?:[\p{P}=+]+|$))+$/u';
    private const UUID_VALUE = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i';
    /** `page_id`, `folderId`, `ids`: names what the call works on. */
    private const IDENTIFIER_KEY = '/(?:(?:^|[_-])(?i:ids?)|[a-z](?:Id|ID)s?)$/';
    /** A long value in a field like `session_id`, `key` or `passphrase` signs somebody in, whatever it looks like. */
    private const SIGN_IN_KEY = '/sess|key|auth|pass/i';
    /** How well-known tokens start: a signed token, and the keys of common services. */
    private const TOKEN_START = '/^(?:eyJ|[spr]k[-_]|gh[a-z]_|github_|glpat-|xox[a-z]-|AKIA|AIza|SG\.)/';

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function redact(array $args): array
    {
        return $this->redactIn($args, '');
    }

    /**
     * @param array<array-key, mixed> $args
     * @param string                  $field the field a list stands in; its items have no name of their own
     *
     * @return array<string, mixed>
     */
    private function redactIn(array $args, string $field): array
    {
        $out = [];
        foreach ($args as $key => $value) {
            $name = is_int($key) ? $field : $key;
            $out[(string) $key] = match (true) {
                1 === preg_match(self::SENSITIVE_KEY, $name) => self::MASK,
                is_array($value) => $this->redactIn($value, $name),
                is_object($value) => (object) $this->redactIn(get_object_vars($value), $name),
                is_string($value) && $this->looksLikeCredential($name, $value) => self::MASK,
                default => $value,
            };
        }

        return $out;
    }

    /**
     * The text of a call's result without the values its arguments hide: a
     * tool may repeat what it was given, as "Sent the mail …" does.
     *
     * @param array<string, mixed> $args
     */
    public function hideIn(string $text, array $args): string
    {
        $hidden = array_filter(self::hidden($args, $this->redact($args)), static fn (string $value): bool => mb_strlen($value) >= self::MIN_HIDDEN_CHARS);

        return str_replace($hidden, self::MASK, $text);
    }

    /**
     * @return list<string>
     */
    private static function hidden(mixed $value, mixed $shown): array
    {
        if (is_string($value)) {
            return self::MASK === $shown ? [$value] : [];
        }
        $out = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $out = [...$out, ...self::hidden($item, is_array($shown) ? $shown[$key] ?? null : $shown)];
        }

        return $out;
    }

    private function looksLikeCredential(string $name, string $value): bool
    {
        if (1 === preg_match(self::AUTH_SCHEME_VALUE, $value)) {
            return 1 !== preg_match(self::WORDS_AFTER_SCHEME, $value);
        }
        if (1 !== preg_match(self::OPAQUE_TOKEN_VALUE, $value) || 1 === preg_match(self::FILE_VALUE, $value)) {
            return false;
        }
        if (1 === preg_match(self::SIGN_IN_KEY, $name) || 1 === preg_match(self::TOKEN_START, $value)) {
            return true;
        }

        return 1 !== preg_match(self::READABLE_VALUE, $value)
            && 1 !== preg_match(self::UUID_VALUE, $value)
            && 1 !== preg_match(self::IDENTIFIER_KEY, $name);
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
