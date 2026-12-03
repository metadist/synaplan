<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Hub;

use OpenApi\Attributes as OA;

/**
 * The shapes the hub endpoints answer with, shared by their response
 * attributes. A change here is an API change: the generated frontend schemas
 * follow it.
 */
final class HubSchemas
{
    /** @var list<string> */
    public const SERVICE_REQUIRED = ['kind', 'id', 'name', 'enabled', 'shareable', 'level', 'tools', 'note'];

    private function __construct()
    {
    }

    public static function tool(): OA\Items
    {
        return new OA\Items(
            type: 'object',
            required: ['name', 'title', 'description', 'inputSchema', 'sideEffect', 'permission', 'service', 'annotations'],
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'mcp__95__search', description: 'The name a client calls the tool by; the same on the MCP server.'),
                new OA\Property(property: 'title', type: 'string', example: 'OpenCloud · search'),
                new OA\Property(property: 'description', type: 'string', example: 'Search files and their metadata.'),
                new OA\Property(property: 'inputSchema', type: 'object', additionalProperties: true, description: 'JSON Schema of the arguments, as the service publishes it.'),
                new OA\Property(property: 'sideEffect', type: 'string', enum: ['read', 'write', 'destructive'], example: 'read'),
                new OA\Property(property: 'permission', type: 'string', enum: ['auto', 'approve'], example: 'auto', description: 'approve: the person approves every call in Synaplan first.'),
                new OA\Property(property: 'service', type: 'object', required: ['kind', 'id', 'name'], properties: [
                    new OA\Property(property: 'kind', type: 'string', enum: ['mcp', 'custom'], example: 'mcp'),
                    new OA\Property(property: 'id', type: 'integer', example: 95),
                    new OA\Property(property: 'name', type: 'string', example: 'OpenCloud'),
                ]),
                new OA\Property(property: 'annotations', type: 'object', additionalProperties: true, description: 'MCP tool hints (readOnlyHint, destructiveHint, …).'),
            ],
        );
    }

    /**
     * @return list<OA\Property>
     */
    public static function callProperties(): array
    {
        return [
            new OA\Property(property: 'success', type: 'boolean', example: true, description: 'True when the tool ran (also when the service answered with an error).'),
            new OA\Property(property: 'status', type: 'string', enum: ['done', 'approval_required', 'refused', 'rejected', 'not_found', 'invalid', 'rate_limited', 'failed', 'timed_out'], example: 'done'),
            new OA\Property(property: 'tool', type: 'string', example: 'mcp__95__search'),
            new OA\Property(property: 'isError', type: 'boolean', example: false, description: 'The service answered and reported an error.'),
            new OA\Property(property: 'text', type: 'string', example: 'Rammstein: 1403840', description: 'The answer as plain text, or why the call did not run.'),
            new OA\Property(property: 'content', type: 'array', items: new OA\Items(type: 'object', additionalProperties: true), description: 'The service\'s content blocks (MCP: text, image, resource, …).'),
            new OA\Property(property: 'structuredContent', nullable: true, description: 'The service\'s structured result, null when it sent none.'),
            self::approval(nullable: true),
            new OA\Property(property: 'retryAfter', type: 'integer', nullable: true, example: null, description: 'Seconds to wait, with status rate_limited.'),
        ];
    }

    /**
     * An approval a hub call asked for.
     */
    public static function approval(bool $nullable = false): OA\Property
    {
        return new OA\Property(property: 'approval', type: 'object', nullable: $nullable, required: ['id', 'status', 'expiresAt'], properties: [
            new OA\Property(property: 'id', type: 'integer', example: 41),
            new OA\Property(property: 'status', type: 'string', enum: ['pending', 'approved', 'rejected', 'expired', 'executed', 'failed'], example: 'pending'),
            new OA\Property(property: 'expiresAt', type: 'integer', example: 1796400000, description: 'Unix time after which the approval no longer runs the call.'),
        ]);
    }

    /**
     * @return list<OA\Property>
     */
    public static function serviceProperties(): array
    {
        return [
            new OA\Property(property: 'kind', type: 'string', enum: ['mcp', 'custom'], example: 'mcp'),
            new OA\Property(property: 'id', type: 'integer', example: 95),
            new OA\Property(property: 'name', type: 'string', example: 'Jira'),
            new OA\Property(property: 'enabled', type: 'boolean', example: true),
            new OA\Property(property: 'shareable', type: 'boolean', example: true, description: 'False for the built-in server of the paired cloud: it needs the browser sign-in.'),
            new OA\Property(property: 'level', type: 'string', enum: ['off', 'read', 'all'], example: 'read'),
            new OA\Property(property: 'tools', type: 'integer', nullable: true, example: 12, description: 'Tools the service lists, null when Synaplan has not read its list yet.'),
            new OA\Property(property: 'note', type: 'string', enum: ['browser_only', 'disabled'], nullable: true, example: null),
        ];
    }
}
