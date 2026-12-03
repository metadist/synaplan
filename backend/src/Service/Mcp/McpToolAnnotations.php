<?php

declare(strict_types=1);

namespace App\Service\Mcp;

/**
 * What the annotations of an MCP tool say about what it does.
 *
 * In the MCP specification `destructiveHint` only means something for a tool
 * that is not read-only: a server that says how destructive a tool is, and
 * not that it only reads, describes a tool that writes. A tool without any
 * hints is not taken for a write here; most read tools carry none.
 */
final class McpToolAnnotations
{
    /**
     * @param array<string, mixed> $annotations
     */
    public static function changesSomething(array $annotations): bool
    {
        $readOnly = $annotations['readOnlyHint'] ?? null;
        if (false === $readOnly || true === ($annotations['destructiveHint'] ?? null)) {
            return true;
        }

        return true !== $readOnly && array_key_exists('destructiveHint', $annotations);
    }

    /**
     * The server says the tool only reads. Calling it again changes nothing.
     *
     * @param array<string, mixed> $annotations
     */
    public static function onlyReads(array $annotations): bool
    {
        return true === ($annotations['readOnlyHint'] ?? null) && !self::changesSomething($annotations);
    }
}
