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
    required: ['amount_eur', 'auto', 'consent_at', 'consent_source', 'state', 'last_error_code', 'hosted_invoice_url', 'payment_method', 'reloads_this_period', 'cap', 'auto_available', 'payer', 'limits'],
    properties: [
        new OA\Property(property: 'amount_eur', type: 'integer', example: 10, description: 'Credit one reload buys. The default of the plan until the person chooses'),
        new OA\Property(property: 'auto', type: 'boolean', example: false, description: 'Whether the budget may be reloaded without a click. True only with a recorded consent and a Stripe subscription'),
        new OA\Property(property: 'consent_at', type: 'integer', format: 'int64', nullable: true, example: 1796990400, description: 'When the person agreed to automatic reloads (Unix time)'),
        new OA\Property(property: 'consent_source', type: 'string', nullable: true, enum: ['checkout', 'plan_page'], example: 'plan_page', description: 'Where they agreed'),
        new OA\Property(property: 'state', type: 'string', enum: ['none', 'pending', 'failed', 'action_required'], example: 'none', description: 'The state of the reload that is in flight'),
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
        new OA\Property(property: 'cap', type: 'integer', example: 3, description: 'How many automatic reloads one billing month allows'),
        new OA\Property(property: 'auto_available', type: 'boolean', example: false, description: 'Whether this install reloads automatically at all. False stops every automatic reload, whatever the person chose'),
        new OA\Property(property: 'payer', type: 'string', enum: ['stripe', 'none', 'other'], example: 'stripe', description: 'Who pays for the account: a Stripe subscription, nobody (reload by hand only), or an app store or partner (no reload)'),
        new OA\Property(
            property: 'limits',
            type: 'object',
            required: ['min_eur', 'max_eur', 'trigger_eur'],
            properties: [
                new OA\Property(property: 'min_eur', type: 'integer', example: 10, description: 'Smallest amount a person can choose'),
                new OA\Property(property: 'max_eur', type: 'integer', example: 500, description: 'Largest amount a person can choose'),
                new OA\Property(property: 'trigger_eur', type: 'number', format: 'float', example: 1.0, description: 'Remaining budget at or under which an automatic reload starts'),
            ],
        ),
    ],
    type: 'object'
)]
final class ReloadSettingsView
{
}
