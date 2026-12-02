<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Hub;

use OpenApi\Attributes as OA;

/**
 * The 200 response of the hub's sharing endpoints: every service of the
 * person (GET), or the one that changed (PUT).
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class HubServicesResponse extends OA\Response
{
    public function __construct(bool $one = false)
    {
        parent::__construct(
            response: 200,
            description: $one ? 'The service with its new level' : 'The services the person may share',
            content: new OA\JsonContent(
                required: ['success', $one ? 'service' : 'services'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    $one
                        ? new OA\Property(property: 'service', type: 'object', required: HubSchemas::SERVICE_REQUIRED, properties: HubSchemas::serviceProperties())
                        : new OA\Property(property: 'services', type: 'array', items: new OA\Items(type: 'object', required: HubSchemas::SERVICE_REQUIRED, properties: HubSchemas::serviceProperties())),
                ],
            ),
        );
    }
}
