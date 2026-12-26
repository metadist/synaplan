<?php

declare(strict_types=1);

namespace App\Service\Tool\Custom;

/**
 * The request body of a custom tool, on its way in, in the store, back to the
 * editor and onto the wire (#4143).
 *
 * PHP decodes a JSON object and a JSON list to the same array, and an empty
 * one of either to `[]`. A body that went through that lost its empty
 * objects: `{}` was stored and sent as `[]`, and `{"filter": {}}` went out as
 * `{"filter": []}`. So a structured body is kept as the JSON text that was
 * sent. Text survives every decode on the way: the request, the `json`
 * column, a bundle.
 *
 * - An empty body (`{}`, `[]`, `""`, `null`, and the text `"{}"` or `"[]"`)
 *   is no body: nothing is stored and nothing is sent.
 * - A stored text that is a JSON object or list is rendered string by string
 *   (every string value and every property name), so what a template puts
 *   into one is escaped. All that is no string is sent as it is stored: an
 *   empty object stays one, and a number keeps every digit.
 * - Any other text is a template of the whole body and is sent as rendered.
 * - A body stored as an array before this is sent as it was, and no longer
 *   when it is empty.
 */
final class CustomToolBody
{
    private const TEXT_FLAGS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE;

    /** One string of a JSON text. No quote stands outside a string, so every match is one. */
    private const STRING = '/"(?:[^"\\\\]++|\\\\.)*+"/s';

    /** One number of a JSON text whose strings are taken out. */
    private const NUMBER = '/-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/';

    private function __construct()
    {
    }

    /**
     * The JSON of a create or update request as the service takes it, with
     * the body of its spec in the stored form.
     *
     * @return array<string, mixed>
     */
    public static function decodeRequest(string $content): array
    {
        $payload = json_decode('' === $content ? '{}' : $content, true);
        if (!\is_array($payload)) {
            return [];
        }
        if (!\is_array($payload['spec'] ?? null) || !\array_key_exists('body', $payload['spec'])) {
            return $payload;
        }

        // Decoded once more with objects as objects, for the body alone.
        $typed = json_decode($content, false);
        $spec = $typed instanceof \stdClass ? ($typed->spec ?? null) : null;
        $body = self::stored($spec instanceof \stdClass ? ($spec->body ?? null) : null);
        if (null === $body) {
            unset($payload['spec']['body']);
        } else {
            $payload['spec']['body'] = $body;
        }

        return $payload;
    }

    /**
     * A spec without a body that is empty.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    public static function withoutEmptyBody(array $spec): array
    {
        if (\array_key_exists('body', $spec) && self::isEmpty($spec['body'])) {
            unset($spec['body']);
        }

        return $spec;
    }

    /**
     * A spec as the template check reads it: a structured body as the texts
     * that are rendered (its string values and its property names), and not
     * as the one text it is stored as. In one text only the first template
     * would be checked, and what JSON escapes (a line break in a value) would
     * be read as written.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    public static function checked(array $spec): array
    {
        if (\is_string($spec['body'] ?? null) && null !== self::structure($spec['body'])) {
            $texts = [];
            self::filled($spec['body'], static function (string $text) use (&$texts): string {
                $texts[] = $text;

                return $text;
            });
            $spec['body'] = $texts;
        }

        return $spec;
    }

    /**
     * A spec as the editor and the API read it: a structured body is the
     * object or list that was sent, not its stored text. A body with a number
     * PHP cannot hold as it is written stays the text it is stored as: as an
     * object it would be answered with other digits, or not at all.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    public static function shown(array $spec): array
    {
        $spec = self::withoutEmptyBody($spec);
        $body = $spec['body'] ?? null;
        // Read as JSON first: only a text that is JSON is searched for its numbers.
        $structure = \is_string($body) ? self::structure($body) : null;
        if (\is_string($body) && null !== $structure && self::holdsItsNumbers($body)) {
            $spec['body'] = $structure;
        }

        return $spec;
    }

    /**
     * Whether every number of a JSON text is in PHP the number that is
     * written. An integer past 64 bits becomes a float with other digits, a
     * fraction with more digits than a float holds loses them, a number past
     * the range of a float becomes zero or infinite, and a zero loses its
     * sign. How a number is written may change (`1.10` and `1.1`, `2E3` and
     * `2000`): that is the same number.
     */
    private static function holdsItsNumbers(string $json): bool
    {
        preg_match_all(self::NUMBER, (string) preg_replace(self::STRING, '""', $json), $numbers);
        foreach (array_unique($numbers[0]) as $number) {
            $value = json_decode($number);
            $held = \is_int($value) || (\is_float($value) && is_finite($value)) ? json_encode($value) : false;
            $written = self::decimal($number);
            if (false === $held || '-0' === $written || self::decimal($held) !== $written) {
                return false;
            }
        }

        return true;
    }

    /**
     * A JSON number as its sign, its digits without the zeros around them,
     * and the power of ten of its last digit: one text for every way of
     * writing the same number.
     */
    private static function decimal(string $number): string
    {
        if (1 !== preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/', $number, $part)) {
            return $number;
        }
        $fraction = $part[3] ?? '';
        $digits = ltrim($part[2].$fraction, '0');
        $kept = rtrim($digits, '0');
        if ('' === $kept) {
            return $part[1].'0';
        }

        return $part[1].$kept.'e'.((int) ($part[4] ?? 0) - \strlen($fraction) + \strlen($digits) - \strlen($kept));
    }

    /**
     * The body of a call, or null when the tool sends none.
     *
     * @param callable(string): string $render fills the templates of one text
     */
    public static function sent(mixed $body, callable $render): ?string
    {
        if (self::isEmpty($body)) {
            return null;
        }
        if (\is_string($body)) {
            return null === self::structure($body) ? $render($body) : self::filled($body, $render);
        }

        return json_encode(self::rendered($body, $render), \JSON_THROW_ON_ERROR);
    }

    /**
     * A JSON text with every string in it rendered. A string the templates
     * leave as it is, and all that stands between the strings, is not
     * touched: decoding a number would make a float of an integer past 64
     * bits, and an empty list of an empty object.
     *
     * @param callable(string): string $render
     */
    private static function filled(string $json, callable $render): string
    {
        return preg_replace_callback(self::STRING, static function (array $match) use ($render): string {
            $text = (string) json_decode($match[0], false, 512, \JSON_THROW_ON_ERROR);
            $filled = $render($text);

            return $filled === $text ? $match[0] : json_encode($filled, self::TEXT_FLAGS);
        }, $json) ?? throw new \JsonException('The body of the tool could not be rendered.');
    }

    /** The stored form of a body decoded with objects as objects; null for none. */
    private static function stored(mixed $body): mixed
    {
        if (self::isEmpty($body)) {
            return null;
        }

        return $body instanceof \stdClass || \is_array($body) ? json_encode($body, self::TEXT_FLAGS) : $body;
    }

    private static function isEmpty(mixed $body): bool
    {
        if (\is_string($body)) {
            // The text of an empty object or list is as empty as the object.
            $body = self::structure($body) ?? $body;
        }

        return null === $body || '' === $body || [] === $body || ($body instanceof \stdClass && [] === get_object_vars($body));
    }

    /**
     * The object or list a text is the JSON of; null for any other text.
     *
     * @return \stdClass|array<array-key, mixed>|null
     */
    private static function structure(string $text): \stdClass|array|null
    {
        if (!\in_array(ltrim($text)[0] ?? '', ['{', '['], true)) {
            return null;
        }
        $decoded = json_decode($text, false);

        return $decoded instanceof \stdClass || \is_array($decoded) ? $decoded : null;
    }

    /**
     * @param callable(string): string $render
     */
    private static function rendered(mixed $value, callable $render): mixed
    {
        if (\is_string($value)) {
            return $render($value);
        }
        if (\is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::rendered($item, $render), $value);
        }
        if ($value instanceof \stdClass) {
            $out = new \stdClass();
            foreach (get_object_vars($value) as $name => $item) {
                $out->{$name} = self::rendered($item, $render);
            }

            return $out;
        }

        return $value;
    }
}
