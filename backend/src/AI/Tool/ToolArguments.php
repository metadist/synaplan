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
            if (!self::fits($value, $property)) {
                return 'the argument "'.self::label((string) $name).'" has the wrong type or value';
            }
        }

        return null;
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
                'array' => \is_array($value) && array_is_list($value),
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

    /** A name the model wrote, safe to say back to it. */
    public static function label(string $name): string
    {
        return mb_substr((string) preg_replace('/[^A-Za-z0-9_.:\-]/', '', $name), 0, 64);
    }
}
