<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Project;

use OpenApi\Attributes as OA;

/** The 429 of a project whose files cannot be read now, with the code that says why. */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class FileReadingRefused extends OA\Response
{
    public function __construct(string $description)
    {
        parent::__construct(response: 429, description: $description, content: new OA\JsonContent(
            required: ['error', 'code'],
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'Your limit for reading files is used up'),
                new OA\Property(property: 'code', type: 'string', description: '`rate_limited` or `budget_used_up`', example: 'rate_limited'),
                new OA\Property(property: 'resetAt', type: 'integer', description: 'Only with `rate_limited`: Unix time at which the next file may be read. Missing when the limit never frees again by itself', example: 1767225600),
            ],
        ));
    }
}
