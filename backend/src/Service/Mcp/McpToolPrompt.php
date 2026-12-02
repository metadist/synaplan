<?php

declare(strict_types=1);

namespace App\Service\Mcp;

/**
 * How the planner reads the tools of MCP servers.
 *
 * Every tool gets one line: its name, its arguments with their types (the
 * required ones first) and its description. While a character budget lasts,
 * a tool's line carries its input schema as compact JSON instead: the types,
 * the required fields, the allowed values and the nested fields, with the
 * schema's references to its own definitions (`$defs`) filled in, so the
 * planner can write an argument like a list of aggregations instead of
 * guessing its shape. The servers the message names get that budget first,
 * for every tool; the other servers get it for the tools whose arguments a
 * signature cannot show (an object, or a list of objects).
 *
 * Everything here comes from the remote server. Descriptions are folded onto
 * one line and the schema is JSON, so nothing a server wrote can start a new
 * prompt line.
 *
 * @phpstan-type Tool array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}
 */
final readonly class McpToolPrompt
{
    /** How much of a description the planner reads when the tool carries its schema. */
    private const LONG_DESCRIPTION_CHARS = 1500;
    /** How much of a description the planner reads next to a signature. */
    private const SHORT_DESCRIPTION_CHARS = 400;
    /** How much of a field's description the schema keeps. */
    private const FIELD_DESCRIPTION_CHARS = 240;
    /** A schema longer than this never goes to the planner, whatever the budget. */
    private const MAX_SCHEMA_CHARS = 8000;
    private const MAX_SCHEMA_DEPTH = 8;
    private const MAX_ENUM_VALUES = 20;
    /** An enum this short is written out in the signature. */
    private const MAX_SIGNATURE_ENUM = 6;
    private const MAX_ARGUMENTS = 40;

    /**
     * The tool lines of each server, in the order given.
     *
     * @param array<int, list<Tool>>               $toolsByServer tools to offer, by server id
     * @param list<int>                            $named         servers the message names
     * @param (callable(int, string): string)|null $hint          text after a tool's name (server id, tool name)
     *
     * @return array<int, list<string>>
     */
    public function lines(array $toolsByServer, array $named, int $budget, ?callable $hint = null): array
    {
        $schemas = [];
        foreach ($this->candidates($toolsByServer, $named) as [$serverId, $index]) {
            $tool = $toolsByServer[$serverId][$index];
            $schema = $this->schema($tool['inputSchema']);
            if (null === $schema) {
                continue;
            }
            $cost = mb_strlen($schema) + $this->longerDescription($tool['description']);
            if ($cost > $budget) {
                continue;
            }
            $budget -= $cost;
            $schemas[$serverId][$index] = $schema;
        }

        $lines = [];
        foreach ($toolsByServer as $serverId => $tools) {
            $lines[$serverId] = [];
            foreach ($tools as $index => $tool) {
                $schema = $schemas[$serverId][$index] ?? null;
                $line = $tool['name']
                    .(null === $schema ? $this->signature($tool['inputSchema']) : '')
                    .(null !== $hint ? $hint($serverId, $tool['name']) : '');
                if ('' !== trim($tool['description'])) {
                    $line .= ' — '.self::oneLine($tool['description'], null === $schema ? self::SHORT_DESCRIPTION_CHARS : self::LONG_DESCRIPTION_CHARS);
                }
                if (null !== $schema) {
                    $line .= "\n          arguments, as JSON of this schema: ".$schema;
                }
                $lines[$serverId][] = $line;
            }
        }

        return $lines;
    }

    /**
     * `(query: string; optional: limit: integer, tags: string[])`, from a
     * tool's input schema. Empty when the tool takes no arguments.
     *
     * @param array<string, mixed> $inputSchema
     */
    public function signature(array $inputSchema): string
    {
        $definitions = self::definitions($inputSchema);
        [$inputSchema] = self::resolved($inputSchema, $definitions, []);
        $properties = is_array($inputSchema['properties'] ?? null) ? $inputSchema['properties'] : [];
        $required = array_flip(array_filter(is_array($inputSchema['required'] ?? null) ? $inputSchema['required'] : [], 'is_string'));
        $must = [];
        $optional = [];
        foreach ($properties as $name => $schema) {
            if (!is_string($name)) {
                continue;
            }
            $entry = self::oneLine($name, 80).(is_array($schema) ? self::typeHint(self::shallow($schema, $definitions)) : '');
            if (isset($required[$name])) {
                $must[] = $entry;
            } else {
                $optional[] = $entry;
            }
        }
        $parts = [];
        if ([] !== $must) {
            $parts[] = implode(', ', array_slice($must, 0, self::MAX_ARGUMENTS));
        }
        if ([] !== $optional) {
            $parts[] = 'optional: '.implode(', ', array_slice($optional, 0, self::MAX_ARGUMENTS));
        }

        return [] === $parts ? '' : '('.implode('; ', $parts).')';
    }

    /**
     * The input schema as one line of compact JSON. Null when the tool takes
     * nothing or the schema is too large to be worth its tokens.
     *
     * @param array<string, mixed> $inputSchema
     */
    public function schema(array $inputSchema): ?string
    {
        $definitions = self::definitions($inputSchema);
        [$root, $refs] = self::resolved($inputSchema, $definitions, []);
        if (!is_array($root['properties'] ?? null) || [] === $root['properties']) {
            return null;
        }
        $json = json_encode(self::compact($root, 0, $definitions, $refs), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return is_string($json) && mb_strlen($json) <= self::MAX_SCHEMA_CHARS ? $json : null;
    }

    /** One prompt line: whitespace folded, at most $max characters. */
    public static function oneLine(string $text, int $max): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($line) > $max ? mb_substr($line, 0, $max - 1).'…' : $line;
    }

    /**
     * The tools in the order they get the budget: every tool of a named
     * server, then the tools of the others whose arguments nest.
     *
     * @param array<int, list<Tool>> $toolsByServer
     * @param list<int>              $named
     *
     * @return list<array{0: int, 1: int}> server id and tool index
     */
    private function candidates(array $toolsByServer, array $named): array
    {
        $first = [];
        $rest = [];
        foreach ($toolsByServer as $serverId => $tools) {
            foreach ($tools as $index => $tool) {
                if (in_array($serverId, $named, true)) {
                    $first[] = [$serverId, $index];
                } elseif (self::nests($tool['inputSchema'])) {
                    $rest[] = [$serverId, $index];
                }
            }
        }

        return [...$first, ...$rest];
    }

    /**
     * Whether an argument is an object or a list of objects: a name and a
     * type do not tell the planner its fields.
     *
     * @param array<string, mixed> $inputSchema
     */
    private static function nests(array $inputSchema): bool
    {
        $definitions = self::definitions($inputSchema);
        [$inputSchema] = self::resolved($inputSchema, $definitions, []);
        foreach (is_array($inputSchema['properties'] ?? null) ? $inputSchema['properties'] : [] as $schema) {
            if (!is_array($schema)) {
                continue;
            }
            $schema = self::shallow($schema, $definitions);
            $object = is_array($schema['items'] ?? null) ? $schema['items'] : $schema;
            if (is_array($object['properties'] ?? null) && [] !== $object['properties']) {
                return true;
            }
        }

        return false;
    }

    /**
     * The definitions a schema's local references point into.
     *
     * @param array<string, mixed> $inputSchema
     *
     * @return array{'$defs': array<mixed>, definitions: array<mixed>}
     */
    private static function definitions(array $inputSchema): array
    {
        return [
            '$defs' => is_array($inputSchema['$defs'] ?? null) ? $inputSchema['$defs'] : [],
            'definitions' => is_array($inputSchema['definitions'] ?? null) ? $inputSchema['definitions'] : [],
        ];
    }

    /**
     * A local reference (`#/$defs/Filter`) replaced by what it names, with
     * what the referring schema says on top. A reference already followed on
     * the way here stays: a schema may refer to itself.
     *
     * @param array<string, mixed>                                    $schema
     * @param array{'$defs': array<mixed>, definitions: array<mixed>} $definitions
     * @param list<string>                                            $refs        the references followed on the way here
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private static function resolved(array $schema, array $definitions, array $refs): array
    {
        while (is_string($schema['$ref'] ?? null) && !in_array($schema['$ref'], $refs, true)) {
            $ref = $schema['$ref'];
            if (1 !== preg_match('~^#/(\$defs|definitions)/([^/]+)$~', $ref, $match)) {
                break;
            }
            $target = $definitions[$match[1]][str_replace(['~1', '~0'], ['/', '~'], $match[2])] ?? null;
            if (!is_array($target)) {
                break;
            }
            unset($schema['$ref']);
            $schema += $target;
            $refs[] = $ref;
        }

        /* @var array<string, mixed> $schema */
        return [$schema, $refs];
    }

    /**
     * A field and its list items with their references filled in, one level
     * deep: what a signature or the nesting check reads.
     *
     * @param array<string, mixed>                                    $schema
     * @param array{'$defs': array<mixed>, definitions: array<mixed>} $definitions
     *
     * @return array<string, mixed>
     */
    private static function shallow(array $schema, array $definitions): array
    {
        [$schema] = self::resolved($schema, $definitions, []);
        if (is_array($schema['items'] ?? null) && !array_is_list($schema['items'])) {
            /** @var array<string, mixed> $items */
            $items = $schema['items'];
            $schema['items'] = self::resolved($items, $definitions, [])[0];
        }

        return $schema;
    }

    /** What the long description costs on top of the short one. */
    private function longerDescription(string $description): int
    {
        $length = mb_strlen(self::oneLine($description, self::LONG_DESCRIPTION_CHARS));

        return max(0, $length - min($length, self::SHORT_DESCRIPTION_CHARS));
    }

    /**
     * `: string`, `: integer[]` or `: "asc"|"desc"` for the signature.
     *
     * @param array<string, mixed> $schema
     */
    private static function typeHint(array $schema): string
    {
        $enum = $schema['enum'] ?? null;
        if (is_array($enum) && [] !== $enum && count($enum) <= self::MAX_SIGNATURE_ENUM) {
            $values = [];
            foreach ($enum as $value) {
                $values[] = self::oneLine((string) json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), 40);
            }

            return ': '.implode('|', $values);
        }
        $type = self::mainType($schema['type'] ?? null);
        if ('array' === $type) {
            $items = is_array($schema['items'] ?? null) ? self::mainType($schema['items']['type'] ?? null) : '';

            return ': '.('' !== $items ? $items : 'any').'[]';
        }

        return '' !== $type ? ': '.$type : '';
    }

    /** The type of a value besides null: `["null", "array"]` is an array. */
    private static function mainType(mixed $type): string
    {
        foreach (is_array($type) ? $type : [$type] as $candidate) {
            if (is_string($candidate) && 'null' !== $candidate) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * What a planner needs of a JSON schema: types, descriptions, allowed
     * values, required fields and the nested fields, nothing else.
     *
     * @param array<string, mixed>                                    $schema
     * @param array{'$defs': array<mixed>, definitions: array<mixed>} $definitions
     * @param list<string>                                            $refs
     *
     * @return array<string, mixed>
     */
    private static function compact(array $schema, int $depth, array $definitions, array $refs): array
    {
        [$schema, $refs] = self::resolved($schema, $definitions, $refs);
        $out = [];
        if (isset($schema['type']) && (is_string($schema['type']) || is_array($schema['type']))) {
            $out['type'] = $schema['type'];
        }
        if (is_string($schema['description'] ?? null) && '' !== trim($schema['description'])) {
            $out['description'] = self::oneLine($schema['description'], self::FIELD_DESCRIPTION_CHARS);
        }
        if (array_key_exists('const', $schema)) {
            $out['const'] = $schema['const'];
        }
        if (is_array($schema['enum'] ?? null)) {
            $out['enum'] = array_slice(array_values($schema['enum']), 0, self::MAX_ENUM_VALUES);
        }
        if ($depth < self::MAX_SCHEMA_DEPTH) {
            $out += self::nested($schema, $depth, $definitions, $refs);
        }
        if (is_array($schema['required'] ?? null) && [] !== $schema['required']) {
            $out['required'] = array_values(array_filter($schema['required'], 'is_string'));
        }

        return $out;
    }

    /**
     * The fields, list items and variants of a schema, compacted.
     *
     * @param array<string, mixed>                                    $schema
     * @param array{'$defs': array<mixed>, definitions: array<mixed>} $definitions
     * @param list<string>                                            $refs
     *
     * @return array<string, mixed>
     */
    private static function nested(array $schema, int $depth, array $definitions, array $refs): array
    {
        $out = [];
        if (is_array($schema['properties'] ?? null)) {
            foreach ($schema['properties'] as $field => $fieldSchema) {
                if (is_string($field) && is_array($fieldSchema)) {
                    $compacted = self::compact($fieldSchema, $depth + 1, $definitions, $refs);
                    $out['properties'][$field] = [] === $compacted ? new \stdClass() : $compacted;
                }
            }
        }
        if (is_array($schema['items'] ?? null) && !array_is_list($schema['items'])) {
            $items = self::compact($schema['items'], $depth + 1, $definitions, $refs);
            $out['items'] = [] === $items ? new \stdClass() : $items;
        }
        foreach (['anyOf', 'oneOf'] as $key) {
            $variants = [];
            foreach (is_array($schema[$key] ?? null) ? $schema[$key] : [] as $variant) {
                if (is_array($variant)) {
                    $variants[] = self::compact($variant, $depth + 1, $definitions, $refs);
                }
            }
            if ([] !== $variants) {
                $out[$key] = $variants;
            }
        }

        return $out;
    }
}
