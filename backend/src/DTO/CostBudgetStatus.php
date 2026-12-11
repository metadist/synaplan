<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

/**
 * The body of `GET /api/v1/subscription/budget`: the account's cost budget
 * for its running billing month.
 *
 * The figures come from {@see \App\Service\Billing\CostBudgetCalculator::status()};
 * {@see \App\Controller\SubscriptionController::budget()} adds the three
 * switches at the end. Money is euros as a string with two decimals.
 */
#[OA\Schema(
    schema: 'CostBudgetStatus',
    properties: [
        new OA\Property(property: 'allowed', type: 'boolean', example: true, description: 'Whether the budget allows another paid call'),
        new OA\Property(property: 'used_cost', type: 'string', example: '2.20', description: 'What this billing month is charged so far: provider cost plus markup'),
        new OA\Property(property: 'raw_cost', type: 'string', example: '2.00', description: 'The provider cost before the markup'),
        new OA\Property(property: 'markup_percent', type: 'number', format: 'float', example: 10.0),
        new OA\Property(property: 'base_budget', type: 'string', example: '10.00', description: 'Same as included_budget; kept for older clients'),
        new OA\Property(property: 'topups', type: 'string', example: '0.00', description: 'One-time top-ups bought in this billing month'),
        new OA\Property(property: 'budget', type: 'string', example: '20.00', description: 'included_budget + credit_balance + topups; 0.00 when the plan has no budget limit'),
        new OA\Property(property: 'remaining', type: 'string', example: '17.80', description: 'budget minus used_cost, never below zero; 0.00 when the plan has no budget limit'),
        new OA\Property(property: 'percent', type: 'number', format: 'float', example: 11.0, description: 'used_cost as a share of budget, 0 to 100'),
        new OA\Property(property: 'period_start', type: 'integer', format: 'int64', example: 1796083200, description: 'First second of the billing month (Unix time)'),
        new OA\Property(property: 'period_end', type: 'integer', format: 'int64', example: 1798761599, description: 'Last second of the billing month (Unix time)'),
        new OA\Property(property: 'included_budget', type: 'string', example: '10.00', description: 'The monthly budget the plan includes; 0.00 means no budget limit'),
        new OA\Property(property: 'credit_balance', type: 'string', example: '10.00', description: 'Reload credit the account holds. It carries over to the next billing month; what this month uses of it is taken off when the month ends'),
        new OA\Property(
            property: 'reload',
            type: 'object',
            nullable: true,
            description: 'The reload of this account; null when the plan has no budget limit',
            required: ['amount_eur', 'auto', 'state'],
            properties: [
                new OA\Property(property: 'amount_eur', type: 'integer', nullable: true, example: 10, description: 'Credit one reload buys, in whole euros excluding tax. Null when the person chose no amount and their plan has no default reload'),
                new OA\Property(property: 'auto', type: 'boolean', example: false, description: 'Whether the budget may be reloaded without a click: the person agreed to it under the subscription that runs now'),
                new OA\Property(property: 'state', type: 'string', enum: ['none', 'pending', 'failed', 'action_required'], example: 'none', description: 'The state of the reload that is in flight'),
            ],
        ),
        new OA\Property(property: 'gate_enabled', type: 'boolean', description: 'Whether a used-up budget stops a new chat turn on this install'),
        new OA\Property(property: 'topup_step_eur', type: 'integer', example: 100),
        new OA\Property(property: 'billing_enabled', type: 'boolean'),
    ],
    type: 'object'
)]
final class CostBudgetStatus
{
}
