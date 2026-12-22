<?php

declare(strict_types=1);

namespace App\DTO\Tool;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SkillOverview',
    required: ['success', 'approvalsEnabled', 'skills'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'approvalsEnabled', type: 'boolean', description: 'Whether a skill can ask first on this instance.', example: true),
        new OA\Property(property: 'skills', type: 'array', items: new OA\Items(
            type: 'object',
            required: ['skill', 'choice', 'choices', 'lockedBy', 'alwaysInChats'],
            properties: [
                new OA\Property(property: 'skill', type: 'string', example: 'calendar_event'),
                new OA\Property(property: 'choice', type: 'string', enum: ['ask', 'always', 'off'], nullable: true, description: 'What holds now. Null for a skill that only reads or answers in the chat: it has no setting.', example: 'ask'),
                new OA\Property(property: 'choices', type: 'array', items: new OA\Items(type: 'string', enum: ['ask', 'always', 'off']), description: 'What the owner may pick. Empty when the skill has no setting or the choice is locked.', example: ['ask', 'always', 'off']),
                new OA\Property(property: 'lockedBy', type: 'string', enum: ['environment', 'administrator'], nullable: true, description: 'Who decided instead of the owner.', example: null),
                new OA\Property(property: 'alwaysInChats', type: 'boolean', description: 'True while an "Always allow" given on an approval card before this page existed still runs the skill without asking in chats, although the choice is "ask". Picking "ask" or "off" takes it back.', example: false),
            ]
        )),
    ]
)]
final class SkillOverview
{
}
