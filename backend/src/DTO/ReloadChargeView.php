<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

/**
 * The body of `POST /api/v1/subscription/reload/now` and
 * `POST /api/v1/subscription/reload/retry`: where the reload stands after
 * the click.
 *
 * Built by {@see \App\Service\Billing\Reload\ReloadOutcome::toArray()}.
 * `amount_eur` is what the reload charges, in whole euros. `credit_eur` is
 * what reached the budget, without tax, so with tax included in the price
 * it is less than the amount.
 */
#[OA\Schema(
    schema: 'ReloadChargeView',
    required: ['state', 'amount_eur', 'credit_eur', 'hosted_invoice_url', 'error_code'],
    properties: [
        new OA\Property(property: 'state', type: 'string', enum: ['paid', 'pending', 'action_required', 'failed', 'none'], example: 'paid', description: 'paid: the budget was reloaded. pending: the charge is not settled yet. action_required: the person pays on the page of the invoice. failed: the card was declined; the reload can be retried. none: the reload was given up and nothing is open'),
        new OA\Property(property: 'amount_eur', type: 'integer', example: 10, description: 'What the reload charges, in whole euros'),
        new OA\Property(property: 'credit_eur', type: 'number', format: 'float', nullable: true, example: 10.0, description: 'The euros added to the budget, excluding tax; null unless the reload is paid'),
        new OA\Property(property: 'hosted_invoice_url', type: 'string', nullable: true, example: null, description: 'Where the person pays the invoice themselves; set while the reload is open and its invoice is finalized'),
        new OA\Property(property: 'error_code', type: 'string', nullable: true, example: null, description: 'Why the charge failed, as the payment provider names it. With state none: paid_not_credited when the reload ended because its paid invoice gave no credit'),
    ],
    type: 'object'
)]
final class ReloadChargeView
{
}
