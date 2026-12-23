<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

/**
 * A chat run as the run card reads it: where it stands and when it worked.
 * Times are Unix seconds.
 */
#[OA\Schema(
    schema: 'ChatRun',
    required: ['id', 'chatId', 'messageId', 'status', 'waitReason', 'reason', 'steps', 'startedAt', 'finishedAt', 'questions', 'continuable', 'stopping'],
    properties: [
        new OA\Property(property: 'id', type: 'string', example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P'),
        new OA\Property(property: 'chatId', type: 'integer', nullable: true, example: 42),
        new OA\Property(property: 'messageId', type: 'integer', nullable: true, example: 1180, description: 'The message the answer is written into; null when it is gone'),
        new OA\Property(property: 'status', type: 'string', enum: ['queued', 'running', 'waiting_for_you', 'completed', 'stopped', 'budget_used', 'interrupted', 'failed'], example: 'running'),
        new OA\Property(property: 'waitReason', type: 'string', nullable: true, enum: ['approval', 'question', 'media'], example: 'question', description: 'What a waiting run waits for: an approval, answers to its questions, or pictures, films or speech it started'),
        new OA\Property(property: 'reason', type: 'string', nullable: true, example: 'answered', description: 'Why the run ended; null while it works'),
        new OA\Property(property: 'steps', type: 'integer', example: 7),
        new OA\Property(property: 'startedAt', type: 'integer', example: 1765270800),
        new OA\Property(property: 'finishedAt', type: 'integer', nullable: true, example: 1765272240),
        new OA\Property(
            property: 'questions',
            type: 'array',
            nullable: true,
            description: 'What the run asks its person while it waits for answers; null otherwise',
            items: new OA\Items(
                required: ['id', 'text', 'options', 'recommended', 'allowText'],
                properties: [
                    new OA\Property(property: 'id', type: 'string', example: 'budget'),
                    new OA\Property(property: 'text', type: 'string', example: 'What is your budget for the hob?'),
                    new OA\Property(property: 'options', type: 'array', items: new OA\Items(type: 'string'), example: ['up to 500', '500 – 1,000', 'above 1,000']),
                    new OA\Property(property: 'recommended', type: 'integer', nullable: true, example: 1, description: 'Index of the option the run would pick'),
                    new OA\Property(property: 'allowText', type: 'boolean', example: true, description: 'Whether a typed answer is taken'),
                    new OA\Property(property: 'multiple', type: 'boolean', example: false, description: 'Whether several options may be ticked; absent on a question asked before this field existed'),
                ],
                type: 'object'
            )
        ),
        new OA\Property(property: 'continuable', type: 'boolean', example: false, description: 'Whether "Keep going" can still be asked of this run: it was stopped, was interrupted or gave up, and its checkpoint is still kept'),
        new OA\Property(property: 'stopping', type: 'boolean', example: false, description: 'Whether Stop was asked for and the run has not ended yet'),
    ],
    type: 'object'
)]
final class ChatRun
{
}
