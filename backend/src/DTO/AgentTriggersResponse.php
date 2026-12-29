<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

/** The triggers of an agent as its page shows them, with the tasks that carry them out. */
#[OA\Schema(
    schema: 'AgentTriggersResponse',
    properties: [
        new OA\Property(property: 'success', type: 'boolean'),
        new OA\Property(property: 'savedTasksEnabled', type: 'boolean'),
        new OA\Property(property: 'availableKinds', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(
            property: 'startsOnRestore',
            type: 'array',
            description: 'The saved tasks that start again when this archived agent is restored. Empty for an agent that is not archived.',
            items: new OA\Items(
                type: 'object',
                required: ['kind', 'name'],
                properties: [
                    new OA\Property(property: 'kind', type: 'string', description: 'schedule or mail', example: 'schedule'),
                    new OA\Property(property: 'name', type: 'string', description: 'The name of the schedule, or the mailbox of the mail rule.', example: 'Weekly report'),
                ]
            )
        ),
        new OA\Property(
            property: 'rows',
            type: 'array',
            items: new OA\Items(
                type: 'object',
                properties: [
                    new OA\Property(property: 'id', type: 'string'),
                    new OA\Property(property: 'kind', type: 'string'),
                    new OA\Property(property: 'group', type: 'string'),
                    new OA\Property(property: 'what', type: 'string'),
                    new OA\Property(property: 'when', type: 'string'),
                    new OA\Property(property: 'does', type: 'string'),
                    new OA\Property(property: 'runsAs', type: 'string'),
                    new OA\Property(property: 'status', type: 'string'),
                    new OA\Property(property: 'savedTaskId', type: 'integer', nullable: true),
                    new OA\Property(property: 'target', type: 'object', additionalProperties: true),
                    new OA\Property(property: 'lastRun', type: 'object', nullable: true, additionalProperties: true),
                ]
            )
        ),
    ],
    type: 'object'
)]
final class AgentTriggersResponse
{
}
