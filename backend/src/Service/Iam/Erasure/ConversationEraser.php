<?php

declare(strict_types=1);

namespace App\Service\Iam\Erasure;

use App\Entity\Chat;
use App\Entity\ChatSummary;
use App\Entity\EmailVerificationAttempt;
use App\Entity\Message;
use App\Message\SearchIndexMessage;
use App\Repository\ChatRepository;
use App\Repository\ChatSummaryRepository;
use App\Repository\EmailVerificationAttemptRepository;
use App\Repository\MessageRepository;
use App\Repository\SharedChatRepository;
use App\Service\Chat\Erasure\ChatEraser;
use App\Service\Chat\Erasure\UnnamedStoredFiles;
use App\Service\Message\ConversationSummaryService;
use App\Service\SmartSearch\Index\Source\ChatDocumentSource;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The user's chats, their other messages, rolling conversation summaries and
 * email verification attempts. A chat goes the way every deleted chat goes
 * ({@see ChatEraser}), as part of the account's transaction.
 *
 * What the user wrote in the chats of others keeps its place there without
 * its words. The summaries of those chats go, because they retell it, and
 * their search rows are written again. The summaries' Redis copies are
 * evicted after the commit; their TTL is the backstop, and it does not depend
 * on any row.
 */
#[AsTaggedItem(priority: 130)]
final readonly class ConversationEraser implements UserDataEraserInterface
{
    /** An account can hold thousands of chats; every table is asked once per batch. */
    private const CHATS_AT_ONCE = 100;

    public function __construct(
        private EntityManagerInterface $em,
        private ChatEraser $chatEraser,
        private UnnamedStoredFiles $storedFiles,
        private ChatRepository $chats,
        private MessageRepository $messages,
        private ChatSummaryRepository $chatSummaries,
        private ConversationSummaryService $summaries,
        private EmailVerificationAttemptRepository $emailVerificationAttempts,
        private SharedChatRepository $sharedChats,
        private MessageBusInterface $bus,
    ) {
    }

    public function erase(UserErasure $erasure): void
    {
        $storedFiles = [];
        foreach (array_chunk($this->chats->idsOf($erasure->userId), self::CHATS_AT_ONCE) as $chatIds) {
            $chats = $this->chatEraser->erase($erasure->userId, $chatIds);
            foreach ($chats->pendingCleanups() as $cleanup) {
                $erasure->afterCommit($cleanup);
            }
            $storedFiles = [...$storedFiles, ...$chats->storedFilesToCheck()];
        }

        $rows = [
            // Without a chat, as earlier releases left some.
            ...$this->messages->findBy(['userId' => $erasure->userId]),
            ...$this->emailVerificationAttempts->findBy(['email' => $erasure->email]),
        ];
        foreach ($rows as $row) {
            $this->em->remove($row);
        }
        $this->chatSummaries->deleteByUser($erasure->userId);

        $this->leaveChatsOfOthers($erasure);
        $erasure->afterTheOthers(fn () => $this->storedFiles->delete($storedFiles));
    }

    private function leaveChatsOfOthers(UserErasure $erasure): void
    {
        $elsewhere = $this->sharedChats->forget($erasure->userId);
        if ([] === $elsewhere) {
            return;
        }
        $this->chatSummaries->deleteByChatIds($elsewhere);
        $erasure->afterCommit(fn () => $this->summaries->evictCached($elsewhere));
        foreach ($this->chats->findOwnerIdsByChatId($elsewhere) as $chatId => $ownerId) {
            $erasure->afterCommit(function () use ($chatId, $ownerId): void {
                $this->bus->dispatch(new SearchIndexMessage(ChatDocumentSource::KIND, $ownerId, (string) $chatId));
            });
        }
    }

    public static function covers(): array
    {
        return [Chat::class, Message::class, ChatSummary::class, EmailVerificationAttempt::class];
    }
}
