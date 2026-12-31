<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Model\FileIndexingRow;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Service\Project\Sharing\ProjectChatReaders;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * What a project chat drops or makes belongs to the project (`03` §20.2).
 * A stored file whose chat is in a project gets the project's folder key and
 * its row; the background unit then indexes and sorts it.
 *
 * The project is read from the chat's own row, never from a request. A file
 * marked short-lived never joins. A full project does not stop the chat: the
 * file stays where it was and the chat says so once. Never throws: a file
 * that could not join must not undo the turn that stored it.
 *
 * Two turns of one project take their files one after the other, so the
 * room check and the "full" notice are not answered twice from the same
 * count.
 */
final readonly class ProjectFileIntake
{
    private const LOCK_PREFIX = 'project-file-intake-';
    private const LOCK_SECONDS = 30;

    public function __construct(
        private ProjectChatReaders $readers,
        private ChatRepository $chats,
        private MessageRepository $messages,
        private ProjectFileRows $rows,
        private ProjectChatFullNotice $full,
        private ProjectFileQueue $queue,
        private VectorStorageFacade $vectors,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private LockFactory $locks,
    ) {
    }

    /**
     * A file a person attached to a message of this chat: one dropped into
     * the chat, or one picked from the library that sits in no folder yet.
     * A file already filed in a library folder or in another project stays
     * there and is only an attachment of the chat (decided 2026-12-07).
     *
     * @return bool whether the file is in the chat's project now
     */
    public function attached(File $file, ?Chat $chat, ?Message $message = null): bool
    {
        return $this->guarded($file, $chat, $message, ProjectFile::ORIGIN_CHAT);
    }

    /**
     * A file the AI made for the message with this ID. A file made outside
     * any chat has no message and joins nothing.
     *
     * @return bool whether the file is in the chat's project now
     */
    public function made(?File $file, ?int $messageId): bool
    {
        if (!$file instanceof File || null === $messageId || $messageId <= 0) {
            return false;
        }
        try {
            $message = $this->messages->find($messageId);
            $chatId = $message?->getChatId();
            $chat = null === $chatId ? null : $this->chats->find($chatId);
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectFileIntake: the chat of a made file could not be read', ['file' => $file->getId(), 'error' => $e->getMessage()]);

            return false;
        }
        if (!$message instanceof Message || Message::personOf($message) !== $file->getUserId()) {
            return false;
        }

        return $this->guarded($file, $chat, $message, ProjectFile::ORIGIN_MADE);
    }

    /**
     * A document of the chat was edited in place. A file that is new to the
     * project joins it; one that is already indexed is indexed again from
     * its new text, so the project's chats do not search the old one.
     *
     * @return bool whether the file is in the chat's project now
     */
    public function edited(?File $file, ?int $messageId): bool
    {
        if (!$this->made($file, $messageId) || !$file instanceof File) {
            return false;
        }
        $indexing = FileIndexingRow::STATUS === $file->getStatus();
        if (!$indexing && File::VECTOR_STATE_VECTORIZED !== $file->getVectorState()) {
            return true;
        }
        try {
            $chatId = $this->messages->find((int) $messageId)?->getChatId();
            $project = $this->readers->projectOf(null === $chatId ? null : $this->chats->find($chatId));
            $row = $project instanceof Project ? $this->rows->record($project, $file, $file->getUserId(), ProjectFile::ORIGIN_MADE, $chatId) : null;
            if ($project instanceof Project && ProjectSourcePresenter::isFromChat($row)) {
                $file->setVectorState(File::VECTOR_STATE_NONE);
                if ($indexing) {
                    // Ends the run on the old text.
                    $file->setStatus('extracted');
                }
                $this->queue->arrived($project, $file, $row);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectFileIntake: an edited file was not indexed again', ['file' => $file->getId(), 'error' => $e->getMessage()]);
        }

        return true;
    }

    private function guarded(File $file, ?Chat $chat, ?Message $message, string $origin): bool
    {
        try {
            return $this->take($file, $chat, $message, $origin);
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectFileIntake: the file stayed outside the project', ['file' => $file->getId(), 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function take(File $file, ?Chat $chat, ?Message $message, string $origin): bool
    {
        // Somebody who only writes in this chat is not in its project, and a file of somebody else is not theirs to add.
        $project = $this->readers->projectFor($chat, $file->getUserId());
        if (!$chat instanceof Chat || !$project instanceof Project
            || null === $file->getId() || $file->isEphemeral()
            || $file->getUserId() !== (null === $message ? $chat->getUserId() : Message::personOf($message))
        ) {
            return false;
        }
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$project->getId(), self::LOCK_SECONDS);
        $lock->acquire(true);
        try {
            return $this->admit($project, $file, $chat, $message, $origin);
        } finally {
            $lock->release();
        }
    }

    private function admit(Project $project, File $file, Chat $chat, ?Message $message, string $origin): bool
    {
        if ($file->getGroupKey() !== $project->getGroupKey()) {
            if (self::inAFolder($file)) {
                return false;
            }
            if (!$this->rows->hasRoom($project, 1)) {
                $this->full->once($chat, $message);

                return false;
            }
            // The folder first: a file that changes its folder loses its old
            // project row (ProjectFileRowRemoval), so the new row is written after.
            $file->setGroupKey($project->getGroupKey());
            $this->em->flush();
        } elseif ($this->rows->has($project, $file)) {
            $this->rows->attachedAgain($project, $file, $chat);

            return true;
        }

        // Also a file that is in the folder without its row yet: it gets the
        // row and the hand-over it missed.
        $row = $this->rows->record($project, $file, $file->getUserId(), $origin, $chat->getId());
        $this->em->flush();
        if (File::VECTOR_STATE_VECTORIZED === $file->getVectorState()) {
            $this->vectors->updateGroupKey($file->getUserId(), (int) $file->getId(), $project->getGroupKey());
        }
        $this->queue->arrived($project, $file, $row);

        return true;
    }

    /**
     * A file a person already filed in a folder of the library, or in
     * another project, is not taken out of it.
     */
    private static function inAFolder(File $file): bool
    {
        $key = $file->getGroupKey();

        return null !== $key && '' !== $key && 'DEFAULT' !== $key;
    }
}
