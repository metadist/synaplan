<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\File;

use OpenApi\Attributes as OA;

/** The 200 of a request that puts a stored file into the index. */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class FileReadingAnswer extends OA\Response
{
    public function __construct(string $description)
    {
        parent::__construct(response: 200, description: $description.', or the rest of a large file still on its way (`pending`)', content: new OA\JsonContent(
            required: ['success'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'pending', type: 'boolean', description: 'A worker indexes the rest of a large file. Its `status` is `vectorizing` until that is done, then `vectorized`, or `extracted` with a `failure`', example: false),
                new OA\Property(property: 'status', type: 'string', example: 'vectorized'),
                new OA\Property(property: 'chunksCreated', type: 'integer', description: 'Entries in the index so far', example: 42),
                new OA\Property(property: 'extractedTextLength', type: 'integer', example: 18234),
                new OA\Property(property: 'groupKey', type: 'string', example: 'customer-support'),
                new OA\Property(property: 'provider', type: 'string', example: 'qdrant'),
            ],
        ));
    }
}
