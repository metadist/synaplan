<?php

declare(strict_types=1);

namespace App\Service\Mcp;

/**
 * What is wrong with the arguments of an MCP tool call, read against the
 * tool's input schema: a required field that is missing, a value of the wrong
 * type or outside its allowed values, and a field the schema does not have
 * where it allows no others.
 *
 * Only what the schema states for certain counts. A level that combines
 * schemas (anyOf, oneOf, allOf, not, $ref) is not checked, so arguments the
 * server would accept are never reported. The sentences go to the model that
 * corrects the call.
 */
final class McpArgumentCheck
{
    public const UNKNOWN_FIELD = 'unknown_field';
    public const MISSING_FIELD = 'missing_field';
    public const WRONG_TYPE = 'wrong_type';
    public const NOT_ALLOWED = 'not_allowed';

    private const MAX_PROBLEMS = 8;
    private const MAX_DEPTH = 8;
    private const MAX_LIST_ITEMS = 50;
    private const MAX_NAMED_FIELDS = 12;

    /** @var list<string> */
    private const COMBINATORS = ['anyOf', 'oneOf', 'allOf', 'not', '$ref'];

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $inputSchema
     *
     * @return list<array{kind: string, text: string}>
     */
    public static function problems(array $arguments, array $inputSchema): array
    {
        $problems = [];
        self::check(self::plain($arguments), $inputSchema, '', 0, $problems);

        return array_slice($problems, 0, self::MAX_PROBLEMS);
    }

    /**
     * The problems as lines for a prompt or a log.
     *
     * @param list<array{kind: string, text: string}> $problems
     */
    public static function describe(array $problems): string
    {
        return implode("\n", array_map(static fn (array $problem): string => '- '.$problem['text'], $problems));
    }

    /**
     * @param list<array{kind: string, text: string}> $problems
     */
    private static function check(mixed $value, array $schema, string $path, int $depth, array &$problems): void
    {
        if ($depth > self::MAX_DEPTH || count($problems) >= self::MAX_PROBLEMS) {
            return;
        }
        foreach (self::COMBINATORS as $key) {
            if (array_key_exists($key, $schema)) {
                return;
            }
        }

        $types = self::types($schema['type'] ?? null);
        if ([] !== $types && !self::matchesAny($value, $types)) {
            $problems[] = [
                'kind' => self::WRONG_TYPE,
                'text' => sprintf('%s is %s, the schema wants %s', self::name($path), self::typeOf($value), implode(' or ', $types)),
            ];

            return;
        }

        $enum = $schema['enum'] ?? null;
        if (is_array($enum) && [] !== $enum && !in_array($value, $enum, true)) {
            $problems[] = [
                'kind' => self::NOT_ALLOWED,
                'text' => sprintf('%s is %s, allowed are %s', self::name($path), self::shown($value), implode(', ', array_map(self::shown(...), array_slice($enum, 0, self::MAX_NAMED_FIELDS)))),
            ];

            return;
        }

        // An empty object decodes to [] like an empty list; the schema says which it is.
        $object = is_array($value) && (!array_is_list($value) || ([] === $value && in_array('object', $types, true)));
        if ($object) {
            self::checkObject($value, $schema, $path, $depth, $problems);
        } elseif (is_array($value) && is_array($schema['items'] ?? null) && !array_is_list($schema['items'])) {
            foreach (array_slice($value, 0, self::MAX_LIST_ITEMS) as $index => $item) {
                self::check($item, $schema['items'], $path.'['.$index.']', $depth + 1, $problems);
            }
        }
    }

    /**
     * @param array<mixed>                            $value
     * @param array<string, mixed>                    $schema
     * @param list<array{kind: string, text: string}> $problems
     */
    private static function checkObject(array $value, array $schema, string $path, int $depth, array &$problems): void
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach (is_array($schema['required'] ?? null) ? $schema['required'] : [] as $field) {
            if (is_string($field) && !array_key_exists($field, $value)) {
                $problems[] = ['kind' => self::MISSING_FIELD, 'text' => sprintf('%s is missing', self::name(self::join($path, $field)))];
            }
        }
        foreach ($value as $field => $child) {
            $field = (string) $field;
            if (array_key_exists($field, $properties)) {
                // A field whose schema is true or false is the schema's own;
                // there is nothing in it to check against.
                if (is_array($properties[$field])) {
                    self::check($child, $properties[$field], self::join($path, $field), $depth + 1, $problems);
                }
                continue;
            }
            $patterns = is_array($schema['patternProperties'] ?? null) ? array_map('strval', array_keys($schema['patternProperties'])) : [];
            if (false === ($schema['additionalProperties'] ?? null) && [] !== $properties && !self::matchesPattern($field, $patterns)) {
                $problems[] = [
                    'kind' => self::UNKNOWN_FIELD,
                    'text' => sprintf(
                        '%s is not a field of %s, its fields are %s%s',
                        self::name(self::join($path, $field)),
                        '' === $path ? 'the arguments' : $path,
                        implode(', ', array_slice(array_map('strval', array_keys($properties)), 0, self::MAX_NAMED_FIELDS)),
                        [] === $patterns ? '' : ', and names matching '.implode(', ', array_slice($patterns, 0, self::MAX_NAMED_FIELDS)),
                    ),
                ];
            }
        }
    }

    /**
     * Whether the schema allows a field by its name (patternProperties). A
     * pattern PHP cannot read counts as a match: a field the server accepts
     * must never be reported.
     *
     * @param list<string> $patterns
     */
    private static function matchesPattern(string $field, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $matched = @preg_match('~'.str_replace('~', '\~', $pattern).'~u', $field);
            if (1 === $matched || false === $matched) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function types(mixed $type): array
    {
        return array_values(array_filter(is_array($type) ? $type : [$type], 'is_string'));
    }

    /**
     * @param list<string> $types
     */
    private static function matchesAny(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $matches = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'null' => null === $value,
                // An empty JSON object and an empty list decode to the same [].
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value) && ([] === $value || !array_is_list($value)),
                default => true,
            };
            if ($matches) {
                return true;
            }
        }

        return false;
    }

    private static function typeOf(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            is_bool($value) => 'a boolean',
            is_int($value), is_float($value) => 'a number',
            is_string($value) => 'a string',
            is_array($value) && array_is_list($value) => 'a list',
            default => 'an object',
        };
    }

    private static function shown(mixed $value): string
    {
        $json = json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return McpToolPrompt::oneLine(is_string($json) ? $json : '?', 60);
    }

    private static function join(string $path, string $field): string
    {
        return '' === $path ? $field : $path.'.'.$field;
    }

    private static function name(string $path): string
    {
        return '' === $path ? 'the arguments' : $path;
    }

    /**
     * Objects as arrays all the way down: the runner may hand over objects
     * it encoded for the wire.
     */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $child) {
            $value[$key] = self::plain($child);
        }

        return $value;
    }
}
