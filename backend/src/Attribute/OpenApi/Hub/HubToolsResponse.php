<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Hub;

use OpenApi\Attributes as OA;

/**
 * The 200 response of GET /api/v1/hub/tools.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class HubToolsResponse extends OA\Response
{
    public function __construct()
    {
        parent::__construct(
            response: 200,
            description: 'The tools this client may call through the hub',
            content: new OA\JsonContent(
                required: ['success', 'tools'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'tools', type: 'array', items: HubSchemas::tool()),
                ],
            ),
        );
    }
}
