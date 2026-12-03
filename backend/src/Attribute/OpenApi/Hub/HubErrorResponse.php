<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Hub;

use OpenApi\Attributes as OA;

/**
 * A refusal of a hub endpoint: `{"success": false, "error": "…"}`.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class HubErrorResponse extends OA\Response
{
    public function __construct(int $response, string $description)
    {
        parent::__construct(response: $response, description: $description, content: new OA\JsonContent(
            required: ['success', 'error'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: false),
                new OA\Property(property: 'error', type: 'string', example: 'Not found'),
            ],
        ));
    }
}
