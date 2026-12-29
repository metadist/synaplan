<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Entity\Chat;
use App\Repository\EmptyChatQuery;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Iam\ResourceKind\ChatDisplayTitle;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Research\Run\ResearchStateStore;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Deletes a chat the app tidies away by itself, and only while it is empty.
 *
 * The browser asks from the list it holds, which can be hours old: the
 * person may have written into that chat on another device since. So the
 * chat is checked here, in the transaction that deletes it, with its row
 * locked. A chat the person named, pinned or shared stays too: it is
 * empty on purpose. Any doubt keeps the chat: a kept empty chat costs
 * nothing, a deleted conversation cannot be brought back.
 */
final readonly class EmptyChatTidying
{
    public function __construct(
        private EntityManagerInterface $em,
        private EmptyChatQuery $emptyChats,
        private ChatRunService $chatRuns,
        private ResearchStateStore $research,
        private ChatDeletionService $deletion,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool false when the chat was kept
     */
    public function deleteIfEmpty(int $userId, Chat $chat): bool
    {
        $chatId = (int) $chat->getId();
        try {
            return $this->em->wrapInTransaction(function () use ($userId, $chat, $chatId): bool {
                if (!$this->emptyChats->lock($userId, $chatId)
                    || $this->emptyChats->hasContent($userId, $chatId)
                    || $this->isNamed($chatId)
                    || $this->emptyChats->isKeptOnPurpose($chatId, ConversationKind::KEY)
                    || $this->isWorkedOn($userId, $chatId)) {
                    return false;
                }
                $this->deletion->deleteOwnedChat($userId, $chat);

                return true;
            });
        } catch (RetryableException $e) {
            // Something of the chat changed while it was being deleted.
            $this->logger->info('Empty chat kept, it is in use', ['chat_id' => $chatId, 'user_id' => $userId, 'exception' => $e]);

            return false;
        }
    }

    /** A title that is not the one a new chat starts with was given by the person. */
    private function isNamed(int $chatId): bool
    {
        $title = $this->emptyChats->title($chatId);

        return '' !== $title && !ChatDisplayTitle::isPlaceholder($title);
    }

    /**
     * A turn opens its run before it stores the question, so this also sees
     * a message that is not in the database yet, whoever sent it. A research
     * run writes its report into the chat only at the end; nobody but the
     * owner can start one there.
     */
    private function isWorkedOn(int $userId, int $chatId): bool
    {
        if ($this->chatRuns->isAnsweringInChat($chatId)) {
            return true;
        }
        foreach ($this->research->runsFor($userId) as $run) {
            if ($chatId === $run->ref->chatId && !$this->research->wasDelivered($run->ref->id)) {
                return true;
            }
        }

        return false;
    }
}
