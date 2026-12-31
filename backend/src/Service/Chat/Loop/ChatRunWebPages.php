<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Messages\Tools\WebFetchBudget;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\Tool\Execution\ToolLimits;

/**
 * The page budget one registry tool call of a run gets, and whether a web
 * call may leave the server at all.
 *
 * The page count is the gateway's pages per message, fresh for each call,
 * as before. A web call (search, page) also gets the room its text may
 * take ({@see WebTextRoom}), from the run's model window, the transcript as
 * it is now and what is left of the payer's monthly budget, read fresh.
 * Any other call keeps the standard room and reads no budget.
 *
 * In a project chat a web call runs only as far as the person asked for the
 * web ({@see ChatRunFilesFirst}).
 */
final readonly class ChatRunWebPages
{
    public function __construct(
        private MessagesGatewayConfig $config,
        private ChatRunBudget $budget,
        private ChatRunLoopLimits $limits,
        private ChatRunFilesFirst $filesFirst,
    ) {
    }

    /**
     * What stands in for a web call (search, page) the run may not make, or
     * null when it may run. A page the person named then has the address as
     * the person wrote it in `$args`, or as the person approved it.
     *
     * @param array<string, mixed> $args
     *
     * @param-out array<string, mixed> $args
     */
    public function heldBack(ChatRunScope $scope, ChatRunState $state, string $tool, array &$args, bool $approved): ?ChatToolResult
    {
        return $this->filesFirst->heldBack($scope, $state, $tool, $args, $approved);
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
