<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Hub;

use OpenApi\Attributes as OA;

/**
 * One answer of POST /api/v1/hub/call: every status answers in the same shape.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class HubCallResponse extends OA\Response
{
    public function __construct(int $response, string $description)
    {
        parent::__construct(
            response: $response,
            description: $description,
            content: new OA\JsonContent(
                required: ['success', 'status', 'tool', 'isError', 'text', 'content', 'structuredContent', 'approval', 'retryAfter'],
                properties: HubSchemas::callProperties(),
            ),
        );
    }
}
