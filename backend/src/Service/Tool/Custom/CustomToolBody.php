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
 * - A stored text that is a JSON object or list is rendered value by value,
 *   so what a template puts into a string is escaped, and encoded again with
 *   its objects as objects.
 * - Any other text is a template of the whole body and is sent as rendered.
 * - A body stored as an array before this is sent as it was, and no longer
 *   when it is empty.
 */
final class CustomToolBody
{
    private const TEXT_FLAGS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE;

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
     * A spec as the template check reads it: a structured body value by
     * value, the way it is rendered, and not as the one text it is stored as.
     * In one text only the first template would be checked, and what JSON
     * escapes (a line break in a value) would be read as written.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    public static function checked(array $spec): array
    {
        if (\is_string($spec['body'] ?? null) && null !== self::structure($spec['body'])) {
            $spec['body'] = json_decode($spec['body'], true);
        }

        return $spec;
    }

    /**
     * A spec as the editor and the API read it: a structured body is the
     * object or list that was sent, not its stored text.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    public static function shown(array $spec): array
    {
        $spec = self::withoutEmptyBody($spec);
        $structure = \is_string($spec['body'] ?? null) ? self::structure($spec['body']) : null;
        if (null !== $structure) {
            $spec['body'] = $structure;
        }

        return $spec;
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
            $structure = self::structure($body);
            if (null === $structure) {
                return $render($body);
            }
            $body = $structure;
        }

        return json_encode(self::rendered($body, $render), \JSON_THROW_ON_ERROR);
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
