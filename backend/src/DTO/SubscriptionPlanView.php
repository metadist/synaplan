<?php

declare(strict_types=1);

namespace App\DTO;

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
 * `frontierModels` names the frontier models the seat rule gives the
 * plan's level on this installation.
 */
#[OA\Schema(
    schema: 'SubscriptionPlanView',
    required: ['id', 'name', 'price', 'appPrice', 'currency', 'interval', 'features'],
    properties: [
        new OA\Property(property: 'id', type: 'string', example: 'CORE'),
        new OA\Property(property: 'name', type: 'string', example: 'CORE'),
        new OA\Property(property: 'seat', type: 'boolean', nullable: true, example: true, description: 'Whether the plan is a seat (EDU, CORE or PRO): a plan for one person that includes usage each month. A client lists what a seat includes from `includedBudget` and `frontierModels`. Always sent as true or false. It is optional in the schema because a server before this field does not send it; a client then prints `features`.'),
        new OA\Property(property: 'stripePriceId', type: 'string', nullable: true, description: 'The Stripe price of the web checkout. Null when the plan is not for sale on the web.'),
        new OA\Property(property: 'iapProductId', type: 'string', nullable: true, description: 'Native in-app purchase product ID the app buys for this tier (Epic 5.5).'),
        new OA\Property(property: 'price', type: 'number', example: 30, description: 'Operator-configured display price from BSUBSCRIPTIONS (reference default when the plan row does not exist yet).'),
        new OA\Property(property: 'appPrice', type: 'number', example: 38.99, description: 'Price when bought in the mobile app: the configured store catalogue price (IAP_STORE_PRICE_*), or web price plus IAP_PRICE_MARKUP_PERCENT snapped to the nearest x.99 point when no fixed store price is set. The native app shows this as its fallback; the store\'s own localized price wins once loaded. The web NEVER shows this.'),
        new OA\Property(property: 'currency', type: 'string', example: 'EUR'),
        new OA\Property(property: 'interval', type: 'string', example: 'month'),
        new OA\Property(property: 'includedBudget', type: 'number', nullable: true, example: 10, description: 'The usage the plan includes each billing month, in euros whatever `currency` the price is in, from its row in BSUBSCRIPTIONS. 0 means the plan has no usage limit. Null when the plan row does not exist yet.'),
        new OA\Property(
            property: 'frontierModels',
            type: 'array',
            nullable: true,
            items: new OA\Items(type: 'string'),
            example: ['GPT-6 Sol', 'Claude Sonnet 5.5', 'Gemini 4 Neon'],
            description: 'The names of the frontier models the plan reaches, each once: the newest version of each model family first (families by their highest output price), then the older versions. They are the chat models of the frontier services (`BILLING/FRONTIER_SERVICES`) assigned to this plan or a cheaper one (`BILLING/PLAN_MODELS`) whose provider this installation has configured. Every plan reaches the models of the other services. Empty when the plan reaches none. Null while the installation does not limit a plan to models (no Stripe billing, or `BILLING/SEAT_MODEL_RULES` off): a client then says nothing about models.',
        ),
        new OA\Property(property: 'features', type: 'array', items: new OA\Items(type: 'string'), description: 'English fallback lines for a client that has no copy of its own for the plan. They never state an amount.'),
    ],
    type: 'object'
)]
final class SubscriptionPlanView
{
}
