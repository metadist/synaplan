<?php

declare(strict_types=1);

namespace App\DTO\Tool;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ApprovalRequestedBy',
    required: ['kind'],
    properties: [
        new OA\Property(property: 'kind', type: 'string', example: 'chat', description: 'chat, task_run, agent_publish, hub (an app asked through the hub and runs the call when it asks again), or unknown.'),
        new OA\Property(property: 'chatId', type: 'integer', nullable: true),
        new OA\Property(property: 'messageId', type: 'integer', nullable: true),
        new OA\Property(property: 'taskId', type: 'integer', nullable: true),
        new OA\Property(property: 'runId', type: 'integer', nullable: true),
        new OA\Property(property: 'nodeId', type: 'string', nullable: true),
        new OA\Property(property: 'agentId', type: 'integer', nullable: true),
        new OA\Property(property: 'chatRunId', type: 'string', nullable: true, description: 'The chat run that waits for the decision; the card belongs to its answer.', example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P'),
    ]
)]
final class ApprovalRequestedBy
{
}
