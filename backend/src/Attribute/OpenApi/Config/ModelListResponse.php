<?php

declare(strict_types=1);

namespace App\Attribute\OpenApi\Config;

use App\DTO\ImageModelRow;
use App\DTO\ModelRow;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * The 200 response of GET /api/v1/config/models: the models grouped by picker, the chat models a higher plan includes, the provider list and the group allow-list summary.
 *
 * Same document as the inline attribute, see {@see RuntimeConfigResponse}.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class ModelListResponse extends OA\Response
{
    public function __construct()
    {
        parent::__construct(
            response: 200,
            description: 'List of available models',
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(
                        property: 'models',
                        type: 'object',
                        properties: [
                            new OA\Property(property: 'CHAT', type: 'array', items: new OA\Items(ref: new Model(type: ModelRow::class))),
                            new OA\Property(
                                property: 'TEXT2PIC',
                                type: 'array',
                                description: 'Text-to-image rows. capabilityPrices.TEXT2PIC is the medium price at the default size.',
                                items: new OA\Items(ref: new Model(type: ImageModelRow::class))
                            ),
                            new OA\Property(
                                property: 'PIC2PIC',
                                type: 'array',
                                description: 'Image-edit rows. capabilityPrices.PIC2PIC is the high price at the default size, which is what an edit is billed.',
                                items: new OA\Items(ref: new Model(type: ImageModelRow::class))
                            ),
                        ]
                    ),
                    new OA\Property(
                        property: 'lockedChat',
                        type: 'array',
                        description: 'Chat models the plan of this account does not include and a plan this client sells or a plan on sale does, each with the plan that would open it, so the picker can show them locked. Empty unless the installation holds its seats to the models of their plan (BILLING.SEAT_MODEL_RULES with Stripe billing on). A model the group allow-list leaves out is not listed.',
                        items: new OA\Items(
                            required: ['id', 'name', 'service', 'providerId', 'availableOn', 'purchasable'],
                            properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 180),
                                new OA\Property(property: 'name', type: 'string', example: 'GPT-6.2 Sol'),
                                new OA\Property(property: 'service', type: 'string', example: 'OpenAI'),
                                new OA\Property(property: 'providerId', type: 'string', example: 'gpt-6.2-sol'),
                                new OA\Property(property: 'released', type: 'string', nullable: true, example: '2026-11', description: 'Month the maker first released this model, YYYY-MM. Null when it is not known.'),
                                new OA\Property(property: 'availableOn', type: 'string', description: 'The name of the lowest plan that includes the model and that the plans page of this client sells to this account; when that page sells none, the lowest plan on sale that includes it.', example: 'PRO'),
                                new OA\Property(property: 'purchasable', type: 'boolean', description: 'Whether the plans page of this client (the web or the app, as its User-Agent names it) sells the named plan to this account. When false the picker shows the row without a link.', example: true),
                            ],
                            type: 'object',
                        )
                    ),
                    new OA\Property(
                        property: 'restricted',
                        type: 'array',
                        description: 'Capabilities a group allow-list limits for this member. A capability that is not listed stays unrestricted.',
                        items: new OA\Items(type: 'string', example: 'CHAT')
                    ),
                    new OA\Property(
                        property: 'groupLimits',
                        description: 'Groups whose model lists were combined for this member. Empty when nothing is restricted.',
                        required: ['names', 'combined'],
                        properties: [
                            new OA\Property(property: 'names', type: 'array', items: new OA\Items(type: 'string', example: 'Sales')),
                            new OA\Property(property: 'combined', type: 'boolean', example: false),
                        ],
                        type: 'object',
                    ),
                    new OA\Property(
                        property: 'providers',
                        type: 'array',
                        description: 'Availability of every registered AI provider on this installation (internal test provider excluded).',
                        items: new OA\Items(
                            properties: [
                                new OA\Property(property: 'name', type: 'string', example: 'groq'),
                                new OA\Property(property: 'displayName', type: 'string', example: 'Groq'),
                                new OA\Property(property: 'available', type: 'boolean', example: true),
                                new OA\Property(property: 'requiresKey', type: 'boolean', description: 'True for cloud providers configured via a platform API key (the key wizard set); false for URL/local providers like Ollama or custom OpenAI-compatible endpoints.', example: true),
                            ]
                        )
                    ),
                ]
            ),
        );
    }
}
