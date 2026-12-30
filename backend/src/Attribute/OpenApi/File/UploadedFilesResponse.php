<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\File;

use OpenApi\Attributes as OA;

/** What an upload answers: the files it took, and each one it refused with the code that says why. */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class UploadedFilesResponse extends OA\Response
{
    public function __construct(int $status, string $description)
    {
        parent::__construct(response: $status, description: $description, content: new OA\JsonContent(
            required: ['success', 'files', 'errors', 'total_time_ms', 'process_level'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', description: 'False as soon as one file was refused', example: false),
                new OA\Property(property: 'files', type: 'array', items: new OA\Items(
                    properties: [
                        new OA\Property(property: 'id', type: 'integer', example: 41),
                        new OA\Property(property: 'filename', type: 'string', example: 'plan.pdf'),
                        new OA\Property(property: 'status', type: 'string', description: '`vectorizing` while a worker indexes the rest of a large file, `error` when the stored file could not be read', example: 'vectorized'),
                        new OA\Property(property: 'vectorized', type: 'boolean', example: true),
                        new OA\Property(property: 'code', type: 'string', description: 'Only when the stored file could not be read or indexed: the reason, as the `failure` of the file in the list', example: 'no_text'),
                    ],
                    type: 'object',
                )),
                new OA\Property(property: 'errors', type: 'array', items: new OA\Items(
                    required: ['filename', 'error', 'code'],
                    properties: [
                        new OA\Property(property: 'filename', type: 'string', example: 'plan.pdf'),
                        new OA\Property(property: 'error', type: 'string', description: 'English, for logs and other clients; an app says the code in the person\'s language', example: 'Rate limit exceeded for FILE_ANALYSIS. Used: 10/10'),
                        new OA\Property(property: 'code', type: 'string', enum: ['type_refused', 'too_large', 'empty', 'rate_limited', 'storage_full', 'failed'], example: 'rate_limited'),
                        new OA\Property(property: 'resetAt', type: 'integer', description: 'Only with `rate_limited`: Unix time at which the next file may be read. Missing when the limit never frees again by itself', example: 1767225600),
                    ],
                    type: 'object',
                )),
                new OA\Property(property: 'total_time_ms', type: 'integer', example: 420),
                new OA\Property(property: 'process_level', type: 'string', example: 'vectorize'),
            ],
        ));
    }
}
