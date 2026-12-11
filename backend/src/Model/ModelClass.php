<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The class of a chat or vision model, by what its output costs: basic,
 * regular or frontier.
 *
 * A seat reaches some of the classes (`BILLING/SEAT_MODEL_CLASSES`).
 * {@see \App\Service\Billing\SeatModelPolicy::classOf()} decides the class
 * of a model. The plans answer names the classes of each plan by the case
 * values ({@see \App\DTO\SubscriptionPlanView}), and the plan page picks
 * its model line from them. The order of the cases is cheapest first.
 */
enum ModelClass: string
{
    case Basic = 'basic';
    case Regular = 'regular';
    case Frontier = 'frontier';
}
