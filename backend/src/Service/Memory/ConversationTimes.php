<?php

declare(strict_types=1);

namespace App\Service\Memory;

use App\Entity\Message;
use App\Repository\ChatBeginQuery;
use App\Service\Message\Chat\ConversationHistoryRenderer;

/**
 * When the earlier messages of a turn were written, for the memory block:
 * a memory that changed since the conversation began says where that
 * change falls ({@see \App\Service\Knowledge\KnowledgeContextFormatter}).
 *
 * Only what the model is shown counts, and only a time that is real.
 */
final readonly class ConversationTimes
{
    public function __construct(
        private ConversationHistoryRenderer $history,
        private ChatBeginQuery $chatBegin,
    ) {
    }

    /**
     * The earlier messages the prompt replays, oldest first.
     *
     * A failed turn is left out as the prompt leaves it out, and so is the
     * message being answered. An incognito chat brings its history in the
     * request, and those messages get made-up times: it has none to give.
     *
     * @param array<int, mixed>    $thread
     * @param array<string, mixed> $options
     *
     * @return list<array{at: int, user: bool}>
     */
    public function earlier(Message $asked, array $thread, array $options): array
    {
        if (!empty($options['incognito'])) {
            return [];
        }

        $earlier = [];
        foreach ($thread as $said) {
            if (!$said instanceof Message || $said === $asked || (null !== $said->getId() && $said->getId() === $asked->getId())) {
                continue;
            }
            if ($this->history->isFailedTurn($said)) {
                continue;
            }
            $earlier[] = ['at' => $said->getUnixTimestamp(), 'user' => 'IN' === $said->getDirection()];
        }

        return $earlier;
    }

    /**
     * When the part of the conversation began that the prompt holds as a
     * summary, or 0 when it holds none. The summary stands for every
     * message before the replayed ones, from the chat's first on.
     *
     * @param array<string, mixed> $options
     */
    public function summarizedSince(Message $asked, array $options): int
    {
        $summary = $options['conversation_summary'] ?? null;
        $chatId = $asked->getChatId();
        if (!\is_string($summary) || '' === trim($summary) || null === $chatId || $chatId <= 0 || !empty($options['incognito'])) {
            return 0;
        }

        return $this->chatBegin->firstMessageTime($chatId) ?? 0;
    }
}
