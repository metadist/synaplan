<?php

declare(strict_types=1);

namespace App\DTO\Tool;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ApprovalResponse',
    required: ['id', 'tool', 'preview', 'status', 'expiresAt', 'created', 'requestedBy'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'tool', type: 'string', example: 'mcp:1:create_ticket'),
        new OA\Property(property: 'sideEffect', type: 'string', enum: ['read', 'write', 'destructive']),
        new OA\Property(property: 'preview', type: 'string', nullable: true, description: 'Title and first details in one line. An ellipsis at its end says that the call was given more: fields has all of it.'),
        new OA\Property(property: 'title', type: 'string', nullable: true, description: 'What the action is called, in the language of the account. Null where only the preview names it.', example: 'Send a mail'),
        new OA\Property(
            property: 'fields',
            type: 'array',
            nullable: true,
            description: 'Everything the call was given, one entry per value, with secrets masked. Null when there is nothing to name; preview then says it all. Plain text: show it as it stands.',
            items: new OA\Items(
                type: 'object',
                required: ['name', 'label', 'values'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', description: 'The name of the argument, with its path inside a nested one.', example: 'to'),
                    new OA\Property(property: 'label', type: 'string', description: 'The same in the language of the account for an action of Synaplan itself, else the name.', example: 'To'),
                    new OA\Property(property: 'values', type: 'array', items: new OA\Items(type: 'string'), description: 'One value, or each of a list. Empty when the call passes an empty value.', example: ['ada@example.com']),
                ]
            )
        ),
        new OA\Property(property: 'status', type: 'string', example: 'pending'),
        new OA\Property(property: 'expiresAt', type: 'integer'),
        new OA\Property(property: 'created', type: 'integer'),
        new OA\Property(property: 'decidedAt', type: 'integer', nullable: true),
        new OA\Property(property: 'decidedBy', type: 'integer', nullable: true),
        new OA\Property(property: 'decidedByName', type: 'string', nullable: true),
        new OA\Property(
            property: 'resolvedRequest',
            type: 'object',
            nullable: true,
            properties: [
                new OA\Property(property: 'method', type: 'string'),
                new OA\Property(property: 'url', type: 'string'),
                new OA\Property(property: 'headers', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string')),
                new OA\Property(property: 'body', type: 'string', nullable: true),
                new OA\Property(property: 'bodyCut', type: 'boolean', description: 'True when body is only the beginning of what is sent.', example: false),
            ]
        ),
        new OA\Property(property: 'canAlwaysAllow', type: 'boolean', description: 'Whether the card offers "Always allow". False where the click would keep or change nothing, such as a tool of your own in a saved task, or an MCP tool that is set to Auto on its connection already.'),
        new OA\Property(property: 'canDecide', type: 'boolean', description: 'False for agent.publish (another administrator decides), and when an administrator is reading another person\'s approval.'),
        new OA\Property(property: 'alwaysAllowScope', type: 'string', enum: ['skill'], nullable: true, description: 'Set to "skill" when "Always allow" on this approval becomes the person\'s own choice for the skill: it then runs without asking in chats and in tasks, and is changed on the Skills page. Absent for every other tool: "Always allow" then sets an MCP tool to Auto on its connection, and lets any other tool run without asking in the person\'s chats, except where an agent answers.', example: 'skill'),
        new OA\Property(
            property: 'connection',
            type: 'object',
            nullable: true,
            description: 'The MCP connection behind an MCP tool, when it is the viewer\'s own. permissions_path is where its permissions are changed.',
            required: ['id', 'name', 'permissions_path'],
            properties: [
                new OA\Property(property: 'id', type: 'integer', example: 4),
                new OA\Property(property: 'name', type: 'string', example: 'Notion'),
                new OA\Property(property: 'permissions_path', type: 'string', example: '/apps/mcp?server=4&tab=permissions'),
            ]
        ),
        new OA\Property(property: 'requestedBy', ref: new Model(type: ApprovalRequestedBy::class)),
    ]
)]
final class ApprovalResponse
{
}
