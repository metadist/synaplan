<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Iam;

use OpenApi\Attributes as OA;

/** One partner, after it was created or changed. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class PartnerOneResponse extends OA\Response
{
    public function __construct(int $status = 200, string $description = 'The partner')
    {
        parent::__construct(
            response: $status,
            description: $description,
            content: new OA\JsonContent(
                required: ['partner'],
                properties: [
                    new OA\Property(property: 'partner', type: 'object', required: PartnerSchemas::PARTNER_REQUIRED, properties: PartnerSchemas::partnerProperties()),
                ],
            ),
        );
    }
}
