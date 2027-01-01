<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Entity\Model;
use App\Entity\User;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\RateLimitService;
use App\Service\Usage\FacadeMeteredChat;
use App\Service\Usage\LegacyUsageWriter;
use App\Service\Usage\PriceSnapshots;
use Psr\Log\LoggerInterface;

/**
 * What a chat completion counts as: a message of the person, or a step of one
 * that was counted before.
 *
 * One coding task takes tens of requests, one for each round of tool calls.
 * Counted as messages they would use up an hour's allowance within a few
 * tasks. So a request that only returns the results of tool calls this account
 * was given ({@see IssuedToolCalls}) is held by the cost budget alone. Where
 * the budget does not hold it, every request counts as a message:
 *
 * - the account has no budget, or the installation does not enforce it,
 * - Synaplan's own tools run, whose web searches the budget does not see,
 * - the model costs nothing, which shows once the model is known.
 */
final readonly class OpenAiTurnMeter
{
    public function __construct(
        private RateLimitService $limits,
        private IssuedToolCalls $issued,
        private PriceSnapshots $prices,
        private PremiumFeatureGate $gate,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Admits a request, before anything is known about its model.
     *
     * @param list<string> $serverTools the Synaplan tools the caller asked for
     *
     * @return bool whether it is a step; {@see isStepOn()} has the last word
     *
     * @throws OpenAiGatewayException when the request must not reach a provider
     */
    public function admit(User $user, OpenAiChatCaller $caller, array $serverTools = []): bool
    {
        if ([] === $caller->returnedCalls || $caller->gated || [] !== $serverTools || !$this->gate->isCostBudgetEnforced()) {
            OpenAiGatewayAdmission::check($this->limits, $user, 'MESSAGES', $caller->gated);

            return false;
        }

        // Working out the budget takes several queries, and a task has tens of requests: once is enough.
        $budget = $this->limits->checkCostBudget($user);
        $isStep = (float) $budget['budget'] > 0 && $this->issued->takeReturns((int) $user->getId(), $caller->conversation, $caller->returnedCalls);
        if (!$isStep) {
            OpenAiGatewayAdmission::checkLimit($this->limits, $user, 'MESSAGES');
        }

        return $budget['allowed'] ? $isStep : throw OpenAiGatewayException::budgetExhausted();
    }

    /**
     * Whether a step {@see admit()} let pass stays one on this model. Tokens
     * that cost nothing never use up a budget, so there it counts as a message
     * after all. The price is the one billing takes now, which can differ from
     * the one on the row of the model. The budget was checked before.
     *
     * @throws OpenAiGatewayException when the request must not reach a provider
     */
    public function isStepOn(User $user, Model $model): bool
    {
        if ($this->prices->isCharged($model)) {
            return true;
        }
        OpenAiGatewayAdmission::checkLimit($this->limits, $user, 'MESSAGES');

        return false;
    }

    /**
     * Meters an answer against the same `MESSAGES` action the request was
     * admitted on. This runs after the answer is produced, and when streaming
     * after it was sent, so a bookkeeping failure must never turn a successful
     * completion into a 500.
     *
     * The facade has written the tokens and the cost of a metered call to a
     * row of its own; the `MESSAGES` row then only counts a message. A step
     * needs none.
     *
     * @param array<string, mixed> $metadata
     */
    public function record(OpenAiChatTurn $turn, array $metadata): void
    {
        if ($turn->isStep && FacadeMeteredChat::isMetered($metadata)) {
            return;
        }
        try {
            LegacyUsageWriter::record($this->limits, $turn->user, 'MESSAGES', $metadata);
        } catch (\Throwable $e) {
            $this->logger->error('OpenAI-compatible: recordUsage failed', [
                'error' => $e->getMessage(),
                'user_id' => $turn->user->getId(),
            ]);
        }
    }
}
