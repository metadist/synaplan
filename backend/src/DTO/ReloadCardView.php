<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

/**
 * The body of `GET /api/v1/subscription/reload/card`: the saved payment
 * method a reload of the signed-in account charges.
 *
 * Built by {@see \App\Service\Billing\Reload\ReloadRecords::card()} from
 * what the payment provider says at that moment. Nothing of it is stored.
 */
#[OA\Schema(
    schema: 'ReloadCardView',
    required: ['card', 'known'],
    properties: [
        new OA\Property(
            property: 'card',
            type: 'object',
            nullable: true,
            description: 'Null when no method can be charged: no running Stripe subscription pays for the account, or its method is neither a card nor Link',
            required: ['kind', 'brand', 'last4', 'exp_month', 'exp_year'],
            properties: [
                new OA\Property(property: 'kind', type: 'string', enum: ['card', 'link'], example: 'card'),
                new OA\Property(property: 'brand', type: 'string', nullable: true, example: 'visa', description: 'The card network as the provider names it; null for Link'),
                new OA\Property(property: 'last4', type: 'string', nullable: true, example: '4242', description: 'The last four digits of the card; null for Link'),
                new OA\Property(property: 'exp_month', type: 'integer', nullable: true, example: 12),
                new OA\Property(property: 'exp_year', type: 'integer', nullable: true, example: 2031),
            ],
        ),
        new OA\Property(property: 'known', type: 'boolean', example: true, description: 'False when the payment provider did not answer: card is null then, and that says nothing about the account'),
    ],
    type: 'object'
)]
final class ReloadCardView
{
}
