<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Hub;

use OpenApi\Attributes as OA;

/**
 * The 200 response of GET /api/v1/hub/approvals/{id}.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class HubApprovalResponse extends OA\Response
{
    public function __construct()
    {
        parent::__construct(
            response: 200,
            description: 'The approval',
            content: new OA\JsonContent(
                required: ['success', 'approval'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    HubSchemas::approval(),
                ],
            ),
        );
    }
}
