<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

/**
 * A run of an incognito chat as its tab reads it. It has no chat and no
 * stored message: the answer and its files come with the run. Times are
 * Unix seconds.
 */
#[OA\Schema(
    schema: 'IncognitoChatRun',
    required: ['id', 'chatId', 'messageId', 'status', 'waitReason', 'reason', 'steps', 'startedAt', 'finishedAt', 'questions', 'continuable', 'stopping', 'answer', 'files'],
    properties: [
        new OA\Property(property: 'id', type: 'string', example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P'),
        new OA\Property(property: 'chatId', type: 'integer', nullable: true, example: null, description: 'Always null: an incognito run has no chat'),
        new OA\Property(property: 'messageId', type: 'integer', nullable: true, example: null, description: 'Always null: an incognito answer is not stored'),
        new OA\Property(property: 'status', type: 'string', enum: ['queued', 'running', 'waiting_for_you', 'completed', 'stopped', 'budget_used', 'interrupted', 'failed'], example: 'completed'),
        new OA\Property(property: 'waitReason', type: 'string', nullable: true, enum: ['approval', 'question', 'media'], example: null),
        new OA\Property(property: 'reason', type: 'string', nullable: true, example: 'answered'),
        new OA\Property(property: 'steps', type: 'integer', example: 4),
        new OA\Property(property: 'startedAt', type: 'integer', example: 1765270800),
        new OA\Property(property: 'finishedAt', type: 'integer', nullable: true, example: 1765270870),
        new OA\Property(
            property: 'questions',
            type: 'array',
            nullable: true,
            description: 'What the run asks while it waits for answers; null otherwise',
            items: new OA\Items(
                required: ['id', 'text', 'options', 'recommended', 'allowText'],
                properties: [
                    new OA\Property(property: 'id', type: 'string', example: 'budget'),
                    new OA\Property(property: 'text', type: 'string', example: 'What is your budget?'),
                    new OA\Property(property: 'options', type: 'array', items: new OA\Items(type: 'string'), example: ['up to 500', 'above 500']),
                    new OA\Property(property: 'recommended', type: 'integer', nullable: true, example: 0),
                    new OA\Property(property: 'allowText', type: 'boolean', example: true),
                    new OA\Property(property: 'multiple', type: 'boolean', example: false),
                ],
                type: 'object'
            )
        ),
        new OA\Property(property: 'continuable', type: 'boolean', example: false, description: 'Whether "Keep going" can be asked: the latest run of the session, stopped, interrupted or given up'),
        new OA\Property(property: 'stopping', type: 'boolean', example: false, description: 'Whether Stop was asked for and the run has not ended yet'),
        new OA\Property(property: 'answer', type: 'string', nullable: true, example: 'Here are the three offers compared.', description: 'The whole answer once the run ended; null while it works'),
        new OA\Property(
            property: 'files',
            type: 'array',
            description: 'The files the run shows under its answer',
            items: new OA\Items(
                required: ['id', 'filename', 'path', 'size', 'type', 'mime'],
                properties: [
                    new OA\Property(property: 'id', type: 'integer', example: 512),
                    new OA\Property(property: 'filename', type: 'string', example: 'offers.xlsx'),
                    new OA\Property(property: 'path', type: 'string', example: '13/000/00013/2026/12/offers_1765270870.xlsx'),
                    new OA\Property(property: 'size', type: 'integer', example: 10240),
                    new OA\Property(property: 'type', type: 'string', example: 'xlsx'),
                    new OA\Property(property: 'mime', type: 'string', example: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
                ],
                type: 'object'
            )
        ),
    ],
    type: 'object'
)]
final class IncognitoChatRun
{
}
