<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Repository\ConversationFileLinkRepository;
use App\Repository\FileRepository;
use App\Repository\SharedChatRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Takes a file out of one chat without deleting it.
 *
 * The file row, its bytes, and its place in the user's files stay. Only the
 * links that make this conversation still "have" the file are cleared, so a
 * later question no longer uses it.
 *
 * Everybody who writes in a chat takes out their own files; its owner also
 * those of the others.
 */
final readonly class ConversationFileDetacher
{
    public function __construct(
        private FileRepository $files,
        private ConversationFileLinkRepository $links,
        private EntityManagerInterface $entityManager,
        private SharedChatRepository $writers,
    ) {
    }

    public function detach(Chat $chat, int $personId, int $fileId): bool
    {
        $file = $this->files->find($fileId);
        $chatId = (int) $chat->getId();
        if (!$file instanceof File || ($file->getUserId() !== $personId
            && ($chat->getUserId() !== $personId || !\in_array($file->getUserId(), $this->writers->otherWriters($chatId), true)))) {
            return false;
        }

        $messages = $this->links->messagesInChatTouchingFile($chat->getUserId(), $chatId, $file);
        if ([] === $messages) {
            return false;
        }

        foreach ($messages as $message) {
            $this->unlink($message, $file);
        }

        $this->entityManager->flush();

        return true;
    }

    private function unlink(Message $message, File $file): void
    {
        $message->removeFile($file);

        if ($this->samePath($message->getFilePath(), $file->getFilePath())) {
            $message->setFilePath('');
            $message->setFile(0);
        }

        if (null !== $file->getMessageId() && $file->getMessageId() === $message->getId()) {
            $file->setMessageId(null);
        }
    }

    private function samePath(string $left, string $right): bool
    {
        $left = ltrim(trim($left), '/');
        $right = ltrim(trim($right), '/');

        return '' !== $left && $left === $right;
    }
}
