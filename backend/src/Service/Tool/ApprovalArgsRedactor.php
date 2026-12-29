<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Service\Tool\Custom\HeaderMap;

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
    /** Ends a preview that does not say everything the call was given. */
    public const MORE = '…';
    /** How many details one line names. */
    public const LINE_PARTS = 6;
    private const MAX_BODY_CHARS = 8192;
    /** A shorter value could be part of any word, so a result keeps it. */
    private const MIN_HIDDEN_CHARS = 8;

    private const SENSITIVE_KEY = '/token|secret|password|passwd|authorization|credential|api[_-]?key/i';
    private const HEADERS_KEY = '/headers$/i';
    /** `{"name": "Authorization", "value": "…"}`: the fields that say what the value next to them is. */
    private const NAMING_KEYS = ['name', 'key', 'header', 'field'];
    /**
     * A header whose name says its value signs the caller in. The card shows
     * the name and a mask: a shared tool is called by someone other than the
     * person who wrote the value into it. Wide on purpose, a mask on a harmless
     * `Idempotency-Key` costs nothing: `auth` covers Authorization,
     * Proxy-Authorization and X-Auth-Key, `cookie` covers Cookie and
     * Set-Cookie, `key` covers X-Api-Key and Ocp-Apim-Subscription-Key.
     */
    private const SECRET_HEADER = '/auth|cookie|token|secret|passw(?:or)?d|key|credential|session|signature/i';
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
        return $this->redactIn($args, '', false);
    }

    /**
     * @param array<array-key, mixed> $args
     * @param string                  $field   the field a list stands in; its items have no name of their own
     * @param bool                    $headers whether these are the headers of a request, where more names stand for a secret
     *
     * @return array<string, mixed>
     */
    private function redactIn(array $args, string $field, bool $headers): array
    {
        $out = [];
        $secret = $headers ? self::SECRET_HEADER : self::SENSITIVE_KEY;
        $namesASecret = self::namesASecret($args, $secret);
        foreach ($args as $key => $value) {
            $name = is_int($key) ? $field : $key;
            $inHeaders = $headers || 1 === preg_match(self::HEADERS_KEY, $name);
            $out[(string) $key] = match (true) {
                1 === preg_match(self::SENSITIVE_KEY, $name),
                $headers && !is_int($key) && !self::isNaming($key, $args) && 1 === preg_match($secret, $name),
                'value' === $key && $namesASecret => self::MASK,
                is_array($value) => $this->redactIn($value, $name, $inHeaders),
                is_object($value) => (object) $this->redactIn(get_object_vars($value), $name, $inHeaders),
                is_string($value) && $inHeaders => self::headerLines($value) ?? ($this->looksLikeCredential($name, $value) ? self::MASK : $value),
                is_string($value) && $this->looksLikeCredential($name, $value) => self::MASK,
                default => $value,
            };
        }

        return $out;
    }

    /**
     * `Cookie: sid=…`, one or more lines: the text with the value of a secret
     * header masked. Null when no line names one.
     */
    private static function headerLines(string $text): ?string
    {
        $masked = preg_replace_callback(
            '/^(\s*([\w-]+)\s*:\s*)\S.*$/mu',
            static fn (array $line): string => 1 === preg_match(self::SECRET_HEADER, $line[2]) ? $line[1].self::MASK : $line[0],
            $text,
        );

        return null === $masked || $masked === $text ? null : $masked;
    }

    /**
     * `key` in `{"key": "Accept", "value": "…"}` is a name, not a key.
     *
     * @param array<array-key, mixed> $args
     */
    private static function isNaming(string $key, array $args): bool
    {
        return in_array($key, self::NAMING_KEYS, true) && array_key_exists('value', $args);
    }

    /**
     * @param array<array-key, mixed> $args
     * @param non-empty-string        $secret the names that stand for one
     */
    private static function namesASecret(array $args, string $secret): bool
    {
        foreach (self::NAMING_KEYS as $key) {
            $name = $args[$key] ?? null;
            if (is_string($name) && 1 === preg_match('/^[\w-]+$/', $name) && 1 === preg_match($secret, $name)) {
                return true;
            }
        }

        return false;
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
        $left = false;
        $redacted = $this->redact($args);
        foreach ($redacted as $key => $value) {
            if (self::isNamedNextToIt($key, $redacted)) {
                continue;
            }
            if (is_scalar($value) || null === $value) {
                $parts[] = $key.': '.(string) $value;
            } elseif (is_array($value) && array_is_list($value) && [] === array_filter($value, static fn (mixed $item): bool => !is_scalar($item))) {
                // A list such as the recipients of a mail is what the person approves; it must show.
                $parts = [] === $value ? $parts : [...$parts, $key.': '.implode(', ', array_map(static fn (int|float|string|bool $item): string => (string) $item, $value))];
            } elseif ([] !== (array) $value) {
                $left = true;
            }
        }
        if ($left || count($parts) > self::LINE_PARTS) {
            $parts = [...array_slice($parts, 0, self::LINE_PARTS), self::MORE];
        }

        return [] === $parts ? $title : $title.self::TITLE_END.implode(', ', $parts);
    }

    /**
     * A file the person sees by name needs no internal number next to it.
     *
     * @param array<string, mixed> $redacted
     */
    public static function isNamedNextToIt(string $key, array $redacted): bool
    {
        return ('file_id' === $key && self::shows($redacted['file'] ?? null))
            || ('file_ids' === $key && self::shows($redacted['files'] ?? null));
    }

    /**
     * The request a call sends, as the card shows it: without the values that
     * sign the caller in, and with the beginning of a long body.
     *
     * @param array<string, mixed>|null $request
     *
     * @return array{method: string, url: string, headers: \stdClass, body: string|null, bodyCut: bool}|null
     */
    public static function request(?array $request): ?array
    {
        if (null === $request) {
            return null;
        }
        $method = strtoupper(trim((string) ($request['method'] ?? '')));
        $url = trim((string) ($request['url'] ?? ''));
        if ('' === $method || '' === $url) {
            return null;
        }
        $headers = [];
        // Read as names and values also where the request was stored with
        // lines (`["Authorization: Bearer …"]`), so a secret is masked by its
        // header name and the card never gets a JSON list.
        foreach (HeaderMap::of($request['headers'] ?? null) as $header => $text) {
            $headers[$header] = 1 === preg_match(self::SECRET_HEADER, (string) $header) ? self::MASK : $text;
        }
        $body = is_string($request['body'] ?? null) ? $request['body'] : null;

        return [
            'method' => $method,
            'url' => $url,
            // An object, also when empty: an empty PHP array would become a JSON list.
            'headers' => (object) $headers,
            'body' => null === $body ? null : mb_substr($body, 0, self::MAX_BODY_CHARS),
            // An earlier release stored the cut body without a word about it: its full length says so.
            'bodyCut' => (bool) ($request['bodyCut'] ?? (mb_strlen((string) $body) >= self::MAX_BODY_CHARS)),
        ];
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

    /** A preview for a sentence about what was done, which goes on after it. */
    public static function withoutMore(string $preview): string
    {
        return (string) preg_replace('/(?:, |'.self::TITLE_END.')'.self::MORE.'$/u', '', $preview);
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
