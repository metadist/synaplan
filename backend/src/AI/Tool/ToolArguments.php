<?php

declare(strict_types=1);

namespace App\AI\Tool;

/**
 * Checks the arguments of a tool call that came as text against the
 * tool's declared schema: the required names, the declared types and
 * enums, and no other name when the schema closes the object. A native
 * call is checked by its provider; a call parsed from text has only this.
 */
final class ToolArguments
{
    /** A value a model wrote for a result it expects from another call of the same reply. */
    private const PLACEHOLDER = '/\$\{[^}]*\}|\{\{[^}]*\}\}|^<[a-z_.]+>$/i';

    /**
     * @param array<mixed>         $args
     * @param array<string, mixed> $schema the `parameters` of the declaration
     *
     * @return string|null what is wrong, or null when the arguments fit
     */
    public static function problem(array $args, array $schema): ?string
    {
        if ([] !== $args && array_is_list($args)) {
            return 'the arguments are a list, not an object';
        }
        $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach (\is_array($schema['required'] ?? null) ? $schema['required'] : [] as $name) {
            if (\is_string($name) && !\array_key_exists($name, $args)) {
                return 'the argument "'.$name.'" is missing';
            }
        }
        foreach ($args as $name => $value) {
            $property = $properties[$name] ?? null;
            if (!\is_array($property)) {
                if (false === ($schema['additionalProperties'] ?? null) || ([] === $properties && isset($schema['properties']))) {
                    return 'the tool has no argument "'.self::label((string) $name).'"';
                }
                continue;
            }
            if (\is_string($value) && 1 === preg_match(self::PLACEHOLDER, $value)
                || \is_array($value) && [] !== array_filter($value, static fn (mixed $item): bool => \is_string($item) && 1 === preg_match(self::PLACEHOLDER, $item))) {
                return 'the argument "'.self::label((string) $name).'" holds a placeholder for a result you do not have yet: make that call in your next reply, after the result arrived';
            }
            if (!self::fits($value, $property)) {
                return 'the argument "'.self::label((string) $name).'" '.self::expected($property);
            }
        }

        return null;
    }

    /**
     * The arguments as the schema types them, where a model wrote a value
     * in a near form: a number or a boolean as a string, one value where
     * a list is asked. Anything else is left for {@see self::problem()}.
     *
     * @param array<mixed>         $args
     * @param array<string, mixed> $schema
     *
     * @return array<mixed>
     */
    public static function fitted(array $args, array $schema): array
    {
        $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($args as $name => $value) {
            $property = $properties[$name] ?? null;
            if (\is_array($property)) {
                $args[$name] = self::near($value, $property);
            }
        }

        return $args;
    }

    /**
     * @param array<string, mixed> $property
     */
    private static function near(mixed $value, array $property): mixed
    {
        $types = (array) ($property['type'] ?? []);
        if (\in_array('array', $types, true)) {
            $items = \is_array($property['items'] ?? null) ? $property['items'] : [];
            $list = \is_array($value) ? $value : (\is_scalar($value) && !\in_array('string', $types, true) ? [$value] : null);
            if (null === $list || !array_is_list($list)) {
                return $value;
            }

            return array_map(static fn (mixed $item): mixed => self::near($item, $items), $list);
        }
        if (!\is_string($value) || \in_array('string', $types, true)) {
            return $value;
        }
        $text = trim($value);

        return match (true) {
            \in_array('integer', $types, true) && 1 === preg_match('/^-?\d{1,18}$/', $text) => (int) $text,
            \in_array('number', $types, true) && is_numeric($text) => (float) $text,
            \in_array('boolean', $types, true) && \in_array(strtolower($text), ['true', 'false'], true) => 'true' === strtolower($text),
            default => $value,
        };
    }

    /**
     * @param array<string, mixed> $property
     */
    private static function expected(array $property): string
    {
        if (\is_array($property['enum'] ?? null)) {
            $values = array_map(static fn (mixed $value): string => self::label(\is_scalar($value) ? (string) $value : ''), \array_slice($property['enum'], 0, 12));

            return 'must be one of: '.implode(', ', $values);
        }
        $types = array_filter((array) ($property['type'] ?? []), '\is_string');

        return [] === $types ? 'has the wrong type or value' : 'must be of type '.self::label(implode('-or-', $types));
    }

    /**
     * @param array<string, mixed> $property
     */
    private static function fits(mixed $value, array $property): bool
    {
        if (\is_array($property['enum'] ?? null) && !\in_array($value, $property['enum'], true)) {
            return false;
        }
        $types = $property['type'] ?? null;
        if (null === $types) {
            return true;
        }
        foreach ((array) $types as $type) {
            $ok = match ($type) {
                'string' => \is_string($value),
                'integer' => \is_int($value) || (\is_float($value) && floor($value) === $value),
                'number' => \is_int($value) || \is_float($value),
                'boolean' => \is_bool($value),
                'array' => \is_array($value) && array_is_list($value) && self::itemsFit($value, $property),
                'object' => \is_array($value) && ([] === $value || !array_is_list($value)),
                'null' => null === $value,
                default => true,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<mixed>          $list
     * @param array<string, mixed> $property
     */
    private static function itemsFit(array $list, array $property): bool
    {
        $items = \is_array($property['items'] ?? null) ? $property['items'] : [];
        foreach ($list as $item) {
            if ([] !== $items && !self::fits($item, $items)) {
                return false;
            }
        }

        return true;
    }

    /** A name the model wrote, safe to say back to it. */
    public static function label(string $name): string
    {
        return mb_substr((string) preg_replace('/[^A-Za-z0-9_.:\-]/', '', $name), 0, 64);
    }
}
