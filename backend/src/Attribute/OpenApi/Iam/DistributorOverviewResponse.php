<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Iam;

use OpenApi\Attributes as OA;

/** The 200 response of GET /api/v1/distributor/overview: numbers only. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class DistributorOverviewResponse extends OA\Response
{
    public function __construct()
    {
        parent::__construct(
            response: 200,
            description: 'The caller\'s partners with their numbers. No account, address or id is in the answer.',
            content: new OA\JsonContent(
                required: ['partners', 'totals', 'activeDays'],
                properties: [
                    new OA\Property(property: 'partners', type: 'array', items: new OA\Items(
                        required: ['slug', 'name', 'status', 'customers', 'activeCustomers'],
                        properties: [
                            new OA\Property(property: 'slug', type: 'string', example: 'northwind'),
                            new OA\Property(property: 'name', type: 'string', example: 'Northwind Schools'),
                            new OA\Property(property: 'status', type: 'string', enum: PartnerSchemas::STATUSES, example: 'active'),
                            new OA\Property(property: 'customers', type: 'integer', example: 42, description: 'Accounts that are not closed.'),
                            new OA\Property(property: 'activeCustomers', type: 'integer', example: 30),
                        ],
                    )),
                    new OA\Property(
                        property: 'totals',
                        type: 'object',
                        required: ['partners', 'customers', 'activeCustomers'],
                        properties: [
                            new OA\Property(property: 'partners', type: 'integer', example: 3),
                            new OA\Property(property: 'customers', type: 'integer', example: 120),
                            new OA\Property(property: 'activeCustomers', type: 'integer', example: 84),
                        ],
                    ),
                    new OA\Property(property: 'activeDays', type: 'integer', example: 30, description: 'For how many days after its last activity a customer counts as active.'),
                ],
            ),
        );
    }
}
