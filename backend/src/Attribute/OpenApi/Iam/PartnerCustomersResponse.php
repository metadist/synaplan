<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Iam;

use OpenApi\Attributes as OA;

/**
 * One page of a partner's customers. An administrator gets account ids; a
 * partner's manager gets the partner it manages beside the page.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PartnerCustomersResponse extends OA\Response
{
    public function __construct(bool $forAdmin)
    {
        $more = $forAdmin ? [] : [
            'partner' => new OA\Property(
                property: 'partner',
                type: 'object',
                required: ['slug', 'name', 'status'],
                properties: [
                    new OA\Property(property: 'slug', type: 'string', example: 'northwind'),
                    new OA\Property(property: 'name', type: 'string', example: 'Northwind Schools'),
                    new OA\Property(property: 'status', type: 'string', enum: PartnerSchemas::STATUSES, example: 'active'),
                ],
            ),
        ];

        parent::__construct(
            response: 200,
            description: $forAdmin ? 'One page of the partner\'s customers' : 'One page of the customers of the partner the caller manages',
            content: PartnerSchemas::customerPage($forAdmin, $more),
        );
    }
}
