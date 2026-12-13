<?php

declare(strict_types=1);

namespace App\DTO;

use App\Model\ModelClass;
use OpenApi\Attributes as OA;

/**
 * One plan in the body of `GET /api/v1/subscription/plans`: what a plan
 * card shows and what a checkout needs to buy it.
 *
 * Built by {@see \App\Service\Billing\PlanCatalogue::response()}. Name,
 * price, currency and the included budget come from the plan's row in
 * BSUBSCRIPTIONS, so an operator changes them without a release. A client
 * shows these amounts and never one of its own. `seat` says whether the
 * plan is one of the seats, so a client keeps no list of them.
 * `modelClasses` is what the seat rule gives the plan's level on this
 * installation.
 */
#[OA\Schema(
    schema: 'SubscriptionPlanView',
    required: ['id', 'name', 'price', 'appPrice', 'currency', 'interval', 'features'],
    properties: [
        new OA\Property(property: 'id', type: 'string', example: 'CORE'),
        new OA\Property(property: 'name', type: 'string', example: 'CORE'),
        new OA\Property(property: 'seat', type: 'boolean', nullable: true, example: true, description: 'Whether the plan is a seat (EDU, CORE or PRO): a plan for one person that includes usage each month. A client lists what a seat includes from `includedBudget` and `modelClasses`. Always sent as true or false. It is optional in the schema because a server before this field does not send it; a client then prints `features`.'),
        new OA\Property(property: 'stripePriceId', type: 'string', nullable: true, description: 'The Stripe price of the web checkout. Null when the plan is not for sale on the web.'),
        new OA\Property(property: 'iapProductId', type: 'string', nullable: true, description: 'Native in-app purchase product ID the app buys for this tier (Epic 5.5).'),
        new OA\Property(property: 'price', type: 'number', example: 30, description: 'Operator-configured display price from BSUBSCRIPTIONS (reference default when the plan row does not exist yet).'),
        new OA\Property(property: 'appPrice', type: 'number', example: 38.99, description: 'Price when bought in the mobile app: the configured store catalogue price (IAP_STORE_PRICE_*), or web price plus IAP_PRICE_MARKUP_PERCENT snapped to the nearest x.99 point when no fixed store price is set. The native app shows this as its fallback; the store\'s own localized price wins once loaded. The web NEVER shows this.'),
        new OA\Property(property: 'currency', type: 'string', example: 'EUR'),
        new OA\Property(property: 'interval', type: 'string', example: 'month'),
        new OA\Property(property: 'includedBudget', type: 'number', nullable: true, example: 10, description: 'The usage the plan includes each billing month, in euros whatever `currency` the price is in, from its row in BSUBSCRIPTIONS. 0 means the plan has no usage limit. Null when the plan row does not exist yet.'),
        new OA\Property(
            property: 'modelClasses',
            type: 'array',
            nullable: true,
            items: new OA\Items(type: 'string', enum: [ModelClass::Basic->value, ModelClass::Regular->value, ModelClass::Frontier->value]),
            example: ['basic', 'regular'],
            description: 'The classes of chat and vision models the plan reaches, cheapest first. Null while the installation does not limit a plan to model classes (no Stripe billing, or `BILLING/SEAT_MODEL_RULES` off): a client then says nothing about models.',
        ),
        new OA\Property(property: 'features', type: 'array', items: new OA\Items(type: 'string'), description: 'English fallback lines for a client that has no copy of its own for the plan. They never state an amount.'),
    ],
    type: 'object'
)]
final class SubscriptionPlanView
{
}
