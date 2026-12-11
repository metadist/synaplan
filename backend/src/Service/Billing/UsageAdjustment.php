<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Repository\UseLogRepository;
use App\Repository\UserRepository;
use App\Service\RateLimitService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Moves what an account is charged in its running billing month by a given
 * amount of euros, for support.
 *
 * The budget charges the cost in BUSELOG plus the operator's markup
 * ({@see CostBudgetCalculator}). So the row written here holds the amount
 * divided by the markup multiplier: the charged cost then moves by the
 * amount that was asked for. A negative amount is goodwill and lowers it.
 *
 * Called by {@see \App\Command\BillingUsageAdjustCommand}. Every adjustment
 * names its reason and its operator, in the row and in the log.
 */
final readonly class UsageAdjustment
{
    /** BUSELOG.BCOST is DECIMAL(10,6): the largest raw cost one row holds, in millionths of a euro. */
    private const LARGEST_RAW_COST = 9_999_999_999;

    public function __construct(
        private UseLogRepository $useLog,
        private UserRepository $users,
        private RateLimitService $rateLimits,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Writes one ADJUSTMENT row that moves the charged cost of $userId by
     * $euros, and returns the raw cost it stored, in euros with six decimals.
     *
     * @throws \InvalidArgumentException when the account does not exist, the reason or the operator is empty, or the amount is zero or too large for one row
     */
    public function adjust(int $userId, float $euros, string $reason, string $operator): string
    {
        $reason = trim($reason);
        $operator = trim($operator);
        if ('' === $reason) {
            throw new \InvalidArgumentException('An adjustment needs a reason.');
        }
        if ('' === $operator) {
            throw new \InvalidArgumentException('An adjustment names the person who made it.');
        }
        if (null === $this->users->find($userId)) {
            throw new \InvalidArgumentException(sprintf('There is no account with the id %d.', $userId));
        }

        // The cost before the markup, rounded to the millionth of a euro the column stores.
        $markupPercent = $this->rateLimits->getMarkupPercent();
        $rawCost = is_finite($euros) ? MicroEuro::fromFloat($euros / (1.0 + $markupPercent / 100.0)) : 0;
        if (0 === $rawCost || abs($rawCost) > self::LARGEST_RAW_COST) {
            throw new \InvalidArgumentException('The amount must not be zero, and its cost before the markup must stay under 10,000 euros.');
        }

        $stored = MicroEuro::toDecimal($rawCost);
        $this->useLog->addAdjustment($userId, $this->clock->now()->getTimestamp(), $stored, [
            'reason' => $reason,
            'operator' => $operator,
            'charged_eur' => number_format($euros, 2, '.', ''),
            'markup_percent' => $markupPercent,
        ]);
        $this->logger->notice('Usage adjusted by support', [
            'user_id' => $userId,
            'charged_eur' => $euros,
            'raw_cost' => $stored,
            'markup_percent' => $markupPercent,
            'reason' => $reason,
            'operator' => $operator,
        ]);

        return $stored;
    }
}
