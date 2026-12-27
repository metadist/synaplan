<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

/**
 * The body of `GET /api/v1/subscription/reload/history`: the reloads of
 * the signed-in account, newest first.
 *
 * Built by {@see \App\Service\Billing\Reload\ReloadRecords::history()}.
 * A reload that was given up is not listed: nothing was paid for it.
 */
#[OA\Schema(
    schema: 'ReloadHistoryView',
    required: ['reloads'],
    properties: [
        new OA\Property(
            property: 'reloads',
            type: 'array',
            description: 'At most 24 reloads, newest first',
            items: new OA\Items(
                type: 'object',
                required: ['id', 'created_at', 'paid_at', 'amount_eur', 'trigger', 'state', 'has_invoice'],
                properties: [
                    new OA\Property(property: 'id', type: 'integer', format: 'int64', example: 4711, description: 'Send it as reload_id with reload/invoice'),
                    new OA\Property(property: 'created_at', type: 'integer', format: 'int64', example: 1798300800, description: 'When the reload was started (Unix time)'),
                    new OA\Property(property: 'paid_at', type: 'integer', format: 'int64', nullable: true, example: 1798300805, description: 'When it was paid (Unix time); null while it is open'),
                    new OA\Property(property: 'amount_eur', type: 'number', format: 'float', example: 20.0, description: 'Of a paid reload: the credit it added, excluding tax. Of an open one: what it was started with'),
                    new OA\Property(property: 'trigger', type: 'string', enum: ['auto', 'manual'], example: 'auto', description: 'auto: it started by itself because the budget ran low. manual: the person clicked'),
                    new OA\Property(property: 'state', type: 'string', enum: ['paid', 'pending', 'failed', 'action_required'], example: 'paid'),
                    new OA\Property(property: 'has_invoice', type: 'boolean', example: true, description: 'Whether reload/invoice has a page for this reload'),
                ],
            ),
        ),
    ],
    type: 'object'
)]
final class ReloadHistoryView
{
}
