<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\ChatRepository;
use App\Repository\ChatSummaryRepository;
use App\Repository\DocumentRevisionRepository;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Repository\ShareRepository;
use App\Service\Digest\MessageDigestMaintenance;
use App\Service\File\FileStorageService;
use App\Service\File\OgImageService;
use App\Service\Iam\ConversationFeedbackCleanup;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\RAG\VectorStorage\VectorStorageInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a chat and the conversation it owned: messages, metadata, plan
 * rows, summary, digests and shares.
 *
 * Files are treated by ownership, not by where they entered (#1826): a file
 * attached to or generated in a chat is an ordinary entry in the user's file
 * manager, so it is detached (BMESSAGEID = NULL) and kept on disk. Only
 * ephemeral files — incognito sessions — belong to the conversation itself
 * and are removed together with their vectors and revisions.
 *
 * The BMESSAGES.BCHATID FK is ON DELETE SET NULL, so removing the chat row
 * alone detaches the conversation instead of deleting it (#1811).
 */
final readonly class ChatDeletionService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ChatRepository $chatRepository,
        private ChatSummaryRepository $chatSummaryRepository,
        private MessageRepository $messageRepository,
        private FileRepository $fileRepository,
        private FileStorageService $fileStorage,
        private MessageDigestMaintenance $digestMaintenance,
        private ShareRepository $shareRepository,
        private OgImageService $ogImageService,
        private VectorStorageInterface $vectorStorage,
        private DocumentRevisionRepository $documentRevisions,
        private ConversationFeedbackCleanup $feedbackCleanup,
    ) {
    }

    public function deleteOwnedChat(int $userId, Chat $chat): void
    {
        if ($chat->getUserId() !== $userId) {
            return;
        }

        $this->purgeConversation($userId, $chat);
        $this->em->flush();
    }

    /**
     * @param list<int> $chatIds
     */
    public function deleteOwnedChats(int $userId, array $chatIds): void
    {
        $seen = [];
        foreach ($chatIds as $chatId) {
            $id = (int) $chatId;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $chat = $this->chatRepository->find($id);
            if (!$chat instanceof Chat || $chat->getUserId() !== $userId) {
                continue;
            }
            $this->purgeConversation($userId, $chat);
        }
        $this->em->flush();
    }

    private function purgeConversation(int $userId, Chat $chat): void
    {
        $chatId = (int) $chat->getId();
        $messages = $this->messageRepository->findAllByChatId($userId, $chatId);
        $messageIds = [];
        foreach ($messages as $message) {
            $id = $message->getId();
            if (null !== $id) {
                $messageIds[] = (int) $id;
            }
        }

        // Derived feedback paraphrases answers from this conversation; it must
        // not outlive the shares, which are deleted below (#2068). Runs first
        // because afterwards neither the messages nor the shares exist.
        $this->feedbackCleanup->withdrawAllDerivedFromMessages($messageIds, $userId);

        $keptPaths = $this->releaseFiles($userId, $messageIds, $messages);

        // Generated media rides the legacy path channel on the message and
        // shares its disk file with the BFILES row that was just kept, so the
        // legacy copy is only removed when no library file still points at it.
        foreach ($messages as $message) {
            $legacyPath = $message->getFilePath();
            if ('' !== $legacyPath && !isset($keptPaths[$legacyPath])) {
                $this->fileStorage->deleteFile($legacyPath);
            }
        }

        // Meta goes with its messages (ChatMessagePurge); plan rows on
        // BMESSAGE_TASKS cascade. The messages go before the digests are
        // deactivated: a digest job stores a digest only while its message
        // exists, so one it stored meanwhile is still deactivated here.
        $this->messageRepository->deleteByChatIds([$chatId]);
        $this->forgetDeleted($messages);

        $this->chatSummaryRepository->deleteByChatId($chatId);
        $this->digestMaintenance->deactivateForChat($userId, $chatId);
        $this->shareRepository->deleteByResource(ConversationKind::KEY, (string) $chatId);
        $this->ogImageService->deleteOgImage($chat);
        $this->em->remove($chat);
    }

    /**
     * The rows are gone, the loaded objects are not. Left managed, a message
     * would point at a chat that no longer exists, and its meta at a message
     * that no longer exists, on the next flush of the same request (a
     * project deleted together with its chats).
     *
     * @param list<Message> $messages
     */
    private function forgetDeleted(array $messages): void
    {
        $deleted = [];
        foreach ($messages as $message) {
            $deleted[spl_object_id($message)] = true;
        }

        $loadedMeta = $this->em->getUnitOfWork()->getIdentityMap()[MessageMeta::class] ?? [];
        foreach ($loadedMeta as $meta) {
            $of = $meta instanceof MessageMeta ? $meta->getMessage() : null;
            if (null !== $of && isset($deleted[spl_object_id($of)])) {
                $this->em->detach($meta);
            }
        }
        foreach ($messages as $message) {
            $this->em->detach($message);
        }
    }

    /**
     * Detach the library files of everybody who wrote in the conversation and
     * remove the session-only (ephemeral) ones. Each file stays in the library
     * of the person it belongs to.
     *
     * @param list<int>     $messageIds
     * @param list<Message> $messages
     *
     * @return array<string, true> disk paths of files that stay in the library
     */
    private function releaseFiles(int $userId, array $messageIds, array $messages): array
    {
        $files = [];
        $people = array_unique([$userId, ...array_map(Message::personOf(...), $messages)]);
        foreach ([] === $messageIds ? [] : $people as $person) {
            foreach ($this->fileRepository->findAllFilesByMessageIds($person, $messageIds) as $file) {
                $files[$this->fileIdentity($file)] = $file;
            }
        }
        foreach ($messages as $message) {
            foreach ($message->getFiles() as $file) {
                if (\in_array($file->getUserId(), $people, true)) {
                    $files[$this->fileIdentity($file)] = $file;
                }
            }
        }

        $keptPaths = [];
        foreach ($files as $file) {
            if ($file->isEphemeral()) {
                $this->removeEphemeralFile($file);
                continue;
            }

            $file->setMessageId(null);
            $path = $file->getFilePath();
            if ('' !== $path) {
                $keptPaths[$path] = true;
            }
        }

        return $keptPaths;
    }

    private function fileIdentity(File $file): string
    {
        $id = $file->getId();

        return null !== $id ? 'id:'.$id : 'obj:'.spl_object_id($file);
    }

    private function removeEphemeralFile(File $file): void
    {
        $fileId = $file->getId();
        if (null !== $fileId) {
            $this->documentRevisions->deleteForFile((int) $fileId);
            $this->vectorStorage->deleteByFile($file->getUserId(), (int) $fileId);
        }

        $path = $file->getFilePath();
        if ('' !== $path) {
            $this->fileStorage->deleteFile($path);
        }
        $this->em->remove($file);
    }
}
