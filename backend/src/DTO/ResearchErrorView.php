<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ResearchErrorView',
    description: 'A research request that was refused. `message` is a sentence the person can read; `field` names what to correct. `type` and `param` make the body an OpenAI error envelope for /v1 clients.',
    required: ['error'],
    properties: [
        new OA\Property(
            property: 'error',
            type: 'object',
            required: ['code', 'field', 'message', 'type', 'param'],
            properties: [
                new OA\Property(property: 'code', type: 'string', enum: ['invalid', 'not_found', 'not_waiting', 'too_many', 'conflict', 'unavailable', 'unauthorized', 'insufficient_quota'], example: 'invalid'),
                new OA\Property(property: 'field', type: 'string', nullable: true, example: 'question'),
                new OA\Property(property: 'message', type: 'string', example: 'The question needs between 1 and 4000 characters.'),
                new OA\Property(property: 'type', type: 'string', enum: ['invalid_request_error', 'rate_limit_error', 'insufficient_quota', 'server_error'], example: 'invalid_request_error'),
                new OA\Property(property: 'param', type: 'string', nullable: true, description: 'Same as `field`.', example: 'question'),
            ],
        ),
    ],
)]
final class ResearchErrorView
{
}
