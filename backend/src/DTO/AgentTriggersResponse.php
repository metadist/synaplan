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
        new OA\Property(property: 'unpublishedChanges', type: 'boolean', description: 'Whether the saved draft or the instructions differ from the published version. A publish without a change is refused and turns no task on.'),
        new OA\Property(property: 'startsOnPublish', type: 'array', description: 'Names of the saved tasks that do not run now and that a publish of the saved draft turns on.', items: new OA\Items(type: 'string', example: 'Weekly report')),
        new OA\Property(property: 'startsOnRestore', type: 'array', description: 'Names of the saved tasks that a restore of this archived agent turns on.', items: new OA\Items(type: 'string', example: 'Weekly report')),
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
                    new OA\Property(property: 'live', type: 'boolean', description: 'Schedules and events: whether a task carries the trigger out and it is on in the published version.'),
                    new OA\Property(property: 'savedTaskId', type: 'integer', nullable: true),
                    new OA\Property(property: 'nextRunAt', type: 'string', format: 'date-time', nullable: true, description: 'Schedules: when the task runs next. Null while it does not run.', example: '2026-12-31T06:00:00+00:00'),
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
