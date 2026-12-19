<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Iam;

use OpenApi\Attributes as OA;

/** The 200 response of GET /api/v1/admin/partners. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PartnerListResponse extends OA\Response
{
    public function __construct()
    {
        parent::__construct(
            response: 200,
            description: 'Every partner with its numbers',
            content: new OA\JsonContent(
                required: ['partners', 'activeDays'],
                properties: [
                    new OA\Property(property: 'partners', type: 'array', items: new OA\Items(required: PartnerSchemas::PARTNER_REQUIRED, properties: PartnerSchemas::partnerProperties())),
                    new OA\Property(property: 'activeDays', type: 'integer', example: 30, description: 'For how many days after its last activity a customer counts as active.'),
                ],
            ),
        );
    }
}
