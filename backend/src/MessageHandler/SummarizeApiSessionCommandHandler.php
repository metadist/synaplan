<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\SummarizeApiSessionCommand;
use App\Service\MessagesGateway\ApiSessionSummaryService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Handler for {@see SummarizeApiSessionCommand}.
 *
 * Runs on the messenger worker so the API request path (a streaming SSE
 * relay for Claude Code) never waits on the summarizer.
 *
 * What it throws was not written into the chat, and the queue hands the
 * request out again. A summary that fails is logged and over: it is cosmetic,
 * and not worth a retry storm against a possibly failing AI provider.
 */
#[AsMessageHandler]
final readonly class SummarizeApiSessionCommandHandler
{
    public function __construct(
        private ApiSessionSummaryService $apiSessionSummaryService,
    ) {
    }

    public function __invoke(SummarizeApiSessionCommand $command): void
    {
        $this->apiSessionSummaryService->record(
            $command->getUserId(),
            $command->getSessionKey(),
            $command->getClient(),
            $command->getModel(),
            $command->getRequestExcerpt(),
            $command->getResponseExcerpt(),
            $command->isInterrupted(),
            $command->getSummaryModelId(),
            $command->getId(),
            $command->getAt(),
        );
    }
}
