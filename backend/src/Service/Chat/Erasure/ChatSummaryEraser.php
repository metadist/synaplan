<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\ChatSummaryRepository;
use App\Service\Message\ConversationSummaryService;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The rolling summary of the conversation and its copy in Redis. A refresh
 * that is still at work reads the chat's row when it writes, so it waits for
 * the commit and then writes nothing.
 */
#[AsTaggedItem(priority: 60)]
final readonly class ChatSummaryEraser implements ChatDataEraserInterface
{
    public function __construct(
        private ChatSummaryRepository $summaries,
        private ConversationSummaryService $cached,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $this->summaries->deleteByChatIds($erasure->chatIds);
        $erasure->afterCommit(fn () => $this->cached->evictCached($erasure->chatIds));
    }

    public static function covers(): array
    {
        return ['BCHATSUMMARIES'];
    }
}
