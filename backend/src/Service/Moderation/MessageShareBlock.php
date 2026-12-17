<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\ModerationBlock;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Repository\ModerationBlockRepository;

/**
 * The older share of a message's file: `/up/…`, served while the message is
 * public ({@see Message::isPublic()}). A block closes these shares, and a
 * message in a blocked chat, or whose file is blocked, cannot open one
 * again until an operator lifts the block.
 */
final readonly class MessageShareBlock
{
    public function __construct(
        private ModerationBlockRepository $blocks,
        private FileRepository $files,
        private MessageRepository $messages,
    ) {
    }

    public function refuses(Message $message): bool
    {
        $chatId = (int) $message->getChatId();
        if ($chatId > 0 && $this->blocks->isBlocked(ModerationBlock::CONTENT_TYPE_CHAT, $chatId)) {
            return true;
        }
        $path = $message->getFilePath();
        if ('' === $path) {
            return false;
        }
        $fileIds = array_map(
            static fn (File $file): int => (int) $file->getId(),
            $this->files->findBy(['filePath' => $path]),
        );

        return [] !== $this->blocks->blockedIds(ModerationBlock::CONTENT_TYPE_FILE, $fileIds);
    }

    public function closeForChat(int $chatId): void
    {
        $this->close($this->messages->findBy(['chatId' => $chatId, 'file' => 1]));
    }

    public function closeForFile(File $file): void
    {
        if ('' === $file->getFilePath()) {
            return;
        }
        $this->close($this->messages->findBy(['filePath' => $file->getFilePath()]));
    }

    /**
     * @param list<Message> $messages
     */
    private function close(array $messages): void
    {
        $closed = false;
        foreach ($messages as $message) {
            if ($message->isPublic()) {
                $message->setPublic(false);
                $closed = true;
            }
        }
        if ($closed) {
            $this->messages->flush();
        }
    }
}
