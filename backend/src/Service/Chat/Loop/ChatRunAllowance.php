<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What a payer may still spend this month, read before a model call of a
 * run. The amount is what the person is billed, in micro-dollars; null
 * means the plan has no monthly budget, so there is no cost limit.
 */
final readonly class ChatRunAllowance
{
    public function __construct(
        public bool $allowed,
        public ?int $leftMicro,
    ) {
    }
}
