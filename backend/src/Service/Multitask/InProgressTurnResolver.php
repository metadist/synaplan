<?php

declare(strict_types=1);

namespace App\Service\Multitask;

use App\Entity\Message;
use App\Entity\MessageMeta;

/**
 * Resolves the in-progress task cards for a chat whose newest turn is still
 * running (#1142).
 *
 * When a user sends a multi-task prompt and then reloads (or returns to the
 * chat) BEFORE the turn finishes, the assistant OUT message row does not exist
 * yet — the chat history endpoint would show only the bare user prompt. This
 * resolver reads the per-node plan rows the DAG executor persists during
 * execution (BMESSAGE_TASKS, keyed on the incoming message id) so the client
 * can render running/completed task cards until the turn completes.
 *
 * Read-only and best-effort: any absence of data yields null and the caller
 * simply returns the persisted messages unchanged.
 */
final readonly class InProgressTurnResolver
{
    public function __construct(
        private TaskPlanStore $taskPlanStore,
    ) {
    }

    /**
     * Build the in-progress turn payload from the messages of the chat, or
     * null when there is no running turn to surface.
     *
     * A running turn is a newest message that is still an inbound (user)
     * message with status 'processing' — the OUT row is only written when the
     * turn completes, so an inbound-and-processing tail means the assistant is
     * still working. In a chat several people write in, messages that get
     * their answer later or none may stand behind it, and what people said to
     * each other.
     *
     * @param list<Message> $messages oldest first
     * @param int|null      $askerId  only a turn this person asked for; null for anybody's
     *
     * @return array{reply_node: string, questionId: int, cards: list<array{nodeId: string, capability: string, kind: string, state: string, text?: string, url?: string, error?: string, query?: string, resultsCount?: int, type?: string}>}|null
     */
    public function resolve(array $messages, ?int $askerId = null): ?array
    {
        $question = array_pop($messages);
        while (null !== $question && self::standsBehind($question)) {
            $question = array_pop($messages);
        }
        if (null === $question || 'IN' !== $question->getDirection() || 'processing' !== $question->getStatus()) {
            return null;
        }
        if (null !== $askerId && Message::personOf($question) !== $askerId) {
            return null;
        }

        $messageId = $question->getId();
        if (null === $messageId) {
            return null;
        }

        $cards = $this->taskPlanStore->loadCards($messageId);
        if ([] === $cards) {
            return null;
        }

        return [
            'reply_node' => $this->pickReplyNode($cards),
            'questionId' => $messageId,
            'cards' => $cards,
        ];
    }

    /** Written while another answer was under way, and not being answered itself. */
    private static function standsBehind(Message $message): bool
    {
        return 'IN' === $message->getDirection()
            && null !== $message->getMeta(MessageMeta::KEY_SHARED)
            && (null !== $message->getMeta(MessageMeta::KEY_AMONG_PEOPLE)
                || \in_array($message->getStatus(), [Message::STATUS_WAITING, Message::STATUS_UNANSWERED, 'cancelled'], true));
    }

    /**
     * Choose the card whose text becomes the reply body: the first text card,
     * falling back to the first card. Empty string when there are no cards
     * (unreachable — the caller guards on a non-empty list).
     *
     * @param list<array{nodeId: string, capability: string, kind: string, state: string, text?: string, url?: string, error?: string, query?: string, resultsCount?: int, type?: string}> $cards
     */
    private function pickReplyNode(array $cards): string
    {
        foreach ($cards as $card) {
            if ('text' === $card['kind']) {
                return $card['nodeId'];
            }
        }

        return $cards[0]['nodeId'] ?? '';
    }
}
