<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Messages\Tools\WebFetchBudget;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\Tool\Execution\ToolLimits;

/**
 * The page budget one registry tool call of a run gets.
 *
 * The page count is the gateway's pages per message, fresh for each call,
 * as before. A web call (search, page) also gets the room its text may
 * take ({@see WebTextRoom}), from the run's model window, the transcript as
 * it is now and what is left of the payer's monthly budget, read fresh.
 * Any other call keeps the standard room and reads no budget.
 */
final readonly class ChatRunWebPages
{
    public function __construct(
        private MessagesGatewayConfig $config,
        private ChatRunBudget $budget,
        private ChatRunLoopLimits $limits,
    ) {
    }

    public function forCall(ChatRunScope $scope, ChatRunState $state, bool $web): WebFetchBudget
    {
        $pages = $this->config->webFetchMaxPerTurn($state->userId);

        return $web ? new WebFetchBudget($pages, $this->room($scope, $state)) : new WebFetchBudget($pages);
    }

    /** Characters one web result of the run may take now. */
    public function room(ChatRunScope $scope, ChatRunState $state): int
    {
        if (null === $state->window) {
            return ToolLimits::RESULT_CHARS;
        }

        return WebTextRoom::chars(
            $state->window,
            ChatRunCostEstimate::size($state),
            $this->limits->compactAtPercent(),
            $state->rates,
            $this->budget->allowance($scope->user),
        );
    }
}
