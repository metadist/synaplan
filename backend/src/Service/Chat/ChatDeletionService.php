<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Doctrine\ReadCommitted;
use App\Entity\Chat;
use App\Service\Chat\Erasure\ChatDataEraserInterface;
use App\Service\Chat\Erasure\ChatEraser;
use App\Service\Chat\Erasure\ChatErasure;
use App\Service\Chat\Erasure\UnnamedStoredFiles;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Deletes a chat with everything that belongs to it, in one transaction: a
 * deletion that fails leaves the chat as it was. What belongs to a chat is
 * told by the erasers ({@see ChatDataEraserInterface}).
 *
 * Redis, the vector stores and the disk follow after the commit, because a
 * rollback cannot bring them back. A failure there is logged and does not
 * report the deleted chat as kept.
 *
 * Other people go on using the installation meanwhile, see {@see ReadCommitted}.
 */
final readonly class ChatDeletionService
{
    /**
     * A write that crosses the deletion can end in a deadlock; on a cluster a
     * write on another node shows up as one at the latest on commit.
     */
    private const ATTEMPTS = 3;

    public function __construct(
        private EntityManagerInterface $em,
        private ChatEraser $eraser,
        private UnnamedStoredFiles $storedFiles,
        private LoggerInterface $logger,
    ) {
    }

    /** @return bool false when the chat was kept, because it belongs to somebody else by now */
    public function deleteOwnedChat(int $userId, Chat $chat): bool
    {
        return $this->delete($userId, (int) $chat->getId(), null);
    }

    /**
     * Deletes the chat only if $stillEligible says so inside the deletion's
     * transaction, before anything else is asked or locked there.
     *
     * @param \Closure(): bool $stillEligible
     *
     * @return bool false when the chat was kept
     */
    public function deleteOwnedChatIf(int $userId, Chat $chat, \Closure $stillEligible): bool
    {
        return $this->delete($userId, (int) $chat->getId(), $stillEligible);
    }

    /**
     * @param (\Closure(): bool)|null $stillEligible
     */
    private function delete(int $userId, int $chatId, ?\Closure $stillEligible): bool
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            throw new \LogicException('A chat is deleted in a transaction of its own, because files, Redis and the vector stores follow its commit. Inside another one call ChatEraser, and run its cleanups and UnnamedStoredFiles after that one.');
        }

        $erasure = ReadCommitted::during($connection, fn (): ?ChatErasure => $this->eraseRows($userId, $chatId, $stillEligible));
        if (null === $erasure || [] === $erasure->chatIds) {
            return false;
        }
        $this->runCleanups($erasure);

        return true;
    }

    /**
     * @param (\Closure(): bool)|null $stillEligible
     *
     * @return ChatErasure|null null when the chat was not eligible
     */
    private function eraseRows(int $userId, int $chatId, ?\Closure $stillEligible): ?ChatErasure
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->em->getConnection()->transactional(
                    fn (): ?ChatErasure => null === $stillEligible || $stillEligible() ? $this->eraser->erase($userId, [$chatId]) : null,
                );
            } catch (DeadlockException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
                $this->logger->info('Chat deletion runs again after a deadlock', ['chat_id' => $chatId, 'attempt' => $attempt]);
            }
        }
    }

    private function runCleanups(ChatErasure $erasure): void
    {
        foreach ([...$erasure->pendingCleanups(), fn () => $this->storedFiles->delete($erasure->storedFilesToCheck())] as $cleanup) {
            try {
                $cleanup();
            } catch (\Throwable $e) {
                $this->logger->error('Chat deletion cleanup failed after the commit', [
                    'user_id' => $erasure->ownerId,
                    'chat_ids' => $erasure->chatIds,
                    'exception' => $e,
                ]);
            }
        }
    }
}
