<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

/**
 * The body of `GET` and `PUT /api/v1/subscription/reload`: what a person
 * chose for their budget reload, and where their reload stands.
 *
 * Built by {@see \App\Service\Billing\Reload\ReloadOverview::for()}. Amounts
 * are whole euros excluding tax.
 */
#[OA\Schema(
    schema: 'ReloadSettingsView',
    required: ['amount_eur', 'auto', 'consent_at', 'consent_source', 'state', 'reload_id', 'reload_amount_eur', 'last_error_code', 'hosted_invoice_url', 'payment_method', 'reloads_this_period', 'cap', 'trigger_eur', 'auto_available', 'payer', 'replaces_topup', 'seat_budget', 'plan_renews', 'limits'],
    properties: [
        new OA\Property(property: 'amount_eur', type: 'integer', nullable: true, example: 10, description: 'Credit one reload buys. The amount the person chose, moved into the limits; the default of the plan until they choose. Null when they chose none and their plan has no default reload: then there is nothing to reload until an amount is stored'),
        new OA\Property(property: 'auto', type: 'boolean', example: false, description: 'Whether the budget may be reloaded without a click. True only with a consent given under the Stripe subscription that runs now, and a chosen amount that is not under limits.min_eur'),
        new OA\Property(property: 'consent_at', type: 'integer', format: 'int64', nullable: true, example: 1796990400, description: 'When the person agreed to automatic reloads (Unix time); null when no consent counts for the subscription that runs now'),
        new OA\Property(property: 'consent_source', type: 'string', nullable: true, enum: ['checkout', 'plan_page'], example: 'plan_page', description: 'Where they agreed'),
        new OA\Property(property: 'state', type: 'string', enum: ['none', 'pending', 'failed', 'action_required'], example: 'none', description: 'The state of the reload that is in flight'),
        new OA\Property(property: 'reload_id', type: 'integer', format: 'int64', nullable: true, example: null, description: 'The reload that is in flight; null when none is. Send it with reload/retry'),
        new OA\Property(property: 'reload_amount_eur', type: 'integer', nullable: true, example: null, description: 'What the reload in flight charges, in whole euros. It was fixed when that reload was started, so it can differ from amount_eur. A retry charges this amount and has to confirm it'),
        new OA\Property(property: 'last_error_code', type: 'string', nullable: true, example: null, description: 'Why the open reload failed'),
        new OA\Property(property: 'hosted_invoice_url', type: 'string', nullable: true, example: null, description: 'Where the person pays the open reload themselves'),
        new OA\Property(
            property: 'payment_method',
            type: 'object',
            nullable: true,
            description: 'The saved payment method; null when none is known',
            required: ['reusable', 'brand', 'last4'],
            properties: [
                new OA\Property(property: 'reusable', type: 'boolean', example: true, description: 'Whether it can be charged without the person'),
                new OA\Property(property: 'brand', type: 'string', nullable: true, example: 'visa'),
                new OA\Property(property: 'last4', type: 'string', nullable: true, example: '4242'),
            ],
        ),
        new OA\Property(property: 'reloads_this_period', type: 'integer', example: 0, description: 'Automatic reloads started in this billing month'),
        new OA\Property(property: 'cap', type: 'integer', example: 5, description: 'How many automatic reloads one billing month allows this account: the number the person chose, never above limits.max_per_period, and limits.max_per_period until they choose'),
        new OA\Property(property: 'trigger_eur', type: 'number', format: 'float', example: 5.0, description: 'The budget left at or under which an automatic reload of this account starts: the whole euros the person chose, or the value they were shown when they switched the automatic reload on, and limits.trigger_eur until then. Always under amount_eur'),
        new OA\Property(property: 'auto_available', type: 'boolean', example: false, description: 'Whether this install reloads automatically at all: the operator switched it on, the budget gate is on, and limits.max_per_period is at least 1. False stops every automatic reload, whatever the person chose'),
        new OA\Property(property: 'payer', type: 'string', enum: ['stripe', 'none', 'other'], example: 'stripe', description: 'Who pays for the account: a Stripe subscription that is running, nobody (reload by hand only; also after a subscription ended or while its invoice is unpaid), or an app store or partner (no reload)'),
        new OA\Property(property: 'replaces_topup', type: 'boolean', example: true, description: 'Whether the dialog at the usage limit offers this account a reload of amount_eur where it offers the other levels a top-up: the account is on EDU, CORE or PRO, its plan has a usage limit, billing is on, no app store or partner bills it, and amount_eur is not null'),
        new OA\Property(property: 'seat_budget', type: 'boolean', example: true, description: 'Whether the account is on EDU, CORE or PRO with a usage limit, on an install that bills. The billing page shows such an account its budget in euros, also when replaces_topup is false because an app store or a partner bills it'),
        new OA\Property(property: 'plan_renews', type: 'boolean', example: true, description: 'Whether the plan adds its monthly amount again when this billing month ends. False when the subscription is cancelled for the end of this billing month or earlier'),
        new OA\Property(
            property: 'limits',
            type: 'object',
            required: ['min_eur', 'max_eur', 'trigger_eur', 'max_per_period'],
            properties: [
                new OA\Property(property: 'min_eur', type: 'integer', example: 10, description: 'Smallest amount a person can choose'),
                new OA\Property(property: 'max_eur', type: 'integer', example: 200, description: 'Largest amount a person can choose'),
                new OA\Property(property: 'trigger_eur', type: 'number', format: 'float', example: 1.0, description: 'Remaining budget at or under which an automatic reload starts for a person who chose none'),
                new OA\Property(property: 'max_per_period', type: 'integer', example: 5, description: 'The most automatic reloads a person can choose for one billing month. 0: this install starts none, and there is nothing to choose'),
            ],
        ),
    ],
    type: 'object'
)]
final class ReloadSettingsView
{
}
