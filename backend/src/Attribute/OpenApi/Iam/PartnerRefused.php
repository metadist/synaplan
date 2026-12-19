<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Iam;

use OpenApi\Attributes as OA;

/** A change to a partner that is refused, with the code that says why. */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class PartnerRefused extends OA\Response
{
    public function __construct(int $status, string $description)
    {
        parent::__construct(response: $status, description: $description, content: PartnerSchemas::refusal());
    }
}
