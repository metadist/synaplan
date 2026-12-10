<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'DesktopCatalogEntry',
    description: 'One selectable model in GET /v1/models/catalog. id is the catalog key service:providerId:tag. The fields after maxOutput are facts for choosing a model; each is left out when the row does not have it.',
    required: ['id', 'providerId', 'service', 'name', 'available', 'unavailableReason'],
    properties: [
        new OA\Property(property: 'id', type: 'string', example: 'ollama:llama3.2:chat'),
        new OA\Property(property: 'providerId', type: 'string', example: 'llama3.2'),
        new OA\Property(property: 'service', type: 'string', example: 'ollama'),
        new OA\Property(property: 'name', type: 'string', example: 'Llama 3.2'),
        new OA\Property(property: 'available', type: 'boolean', example: true),
        new OA\Property(
            property: 'unavailableReason',
            type: 'string',
            nullable: true,
            enum: ['provider_unavailable', 'not_pulled'],
            example: null,
        ),
        new OA\Property(
            property: 'maxOutput',
            type: 'integer',
            nullable: true,
            description: 'Provider output ceiling from meta.max_output. Omitted when unknown. Desktop caps plain chat at min(maxOutput, 16384), or 8192 when absent.',
            example: 16384,
        ),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'The catalog description of the model, in English: the row\'s own text, or the one seeded with the catalog. Omitted when the row has neither.', example: 'Fast general chat model.'),
        new OA\Property(property: 'quality', type: 'number', nullable: true, description: 'Quality figure of the catalog, 0 to 10. Omitted when unknown.', example: 8.5),
        new OA\Property(property: 'priceKnown', type: 'boolean', description: 'False when the row was imported from a listing that published no price. The prices are then omitted.', example: true),
        new OA\Property(property: 'priceIn', type: 'number', nullable: true, description: 'USD per input unit (priceInUnit). Omitted when the price is not known.', example: 0.15),
        new OA\Property(property: 'priceOut', type: 'number', nullable: true, description: 'USD per output unit (priceOutUnit). Omitted when the price is not known.', example: 0.6),
        new OA\Property(property: 'priceInUnit', type: 'string', nullable: true, description: 'Unit of priceIn. `per1M` is one million tokens.', example: 'per1M'),
        new OA\Property(property: 'priceOutUnit', type: 'string', nullable: true, description: 'Unit of priceOut. `per1M` is one million tokens.', example: 'per1M'),
        new OA\Property(property: 'country', type: 'string', nullable: true, description: 'Where the model processes data: an ISO 3166-1 alpha-2 code in upper case, or `EU`. The row\'s own jurisdiction wins over the provider\'s. Omitted when not published.', example: 'US'),
        new OA\Property(property: 'local', type: 'boolean', nullable: true, description: 'True when the model runs on the operator\'s own machines. A model on an OpenAI-compatible endpoint is local only when its row says so, because such an endpoint can be any host. Omitted otherwise.', example: true),
        new OA\Property(property: 'features', type: 'array', nullable: true, items: new OA\Items(type: 'string', example: 'reasoning'), description: 'Feature names of the catalog row. Omitted when the row lists none.'),
        new OA\Property(property: 'contextWindow', type: 'integer', nullable: true, description: 'Tokens in and out together. Omitted when unknown.', example: 128000),
        new OA\Property(property: 'effortLevels', type: 'array', nullable: true, items: new OA\Items(type: 'string', example: 'medium'), description: 'Effort levels a client can set for this model as `output_config.effort` in the body of POST /v1/messages, cheapest first. Omitted when the gateway passes no level on to this model\'s provider.'),
        new OA\Property(property: 'effortDefault', type: 'string', nullable: true, description: 'The level a request runs at when it names none. Listed only where the gateway chooses that level: for OpenAI reasoning models, the cheapest level of the family. Omitted where the provider decides (Anthropic, Gemini). Present only together with effortLevels.', example: 'low'),
    ],
)]
final class DesktopCatalogEntry
{
}
