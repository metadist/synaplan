<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\MessageRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A file a tool of the run made shows under the run's answer, and later
 * tools find it in the chat by its ID.
 */
final readonly class ChatRunReplyFiles
{
    public function __construct(
        private MessageRepository $messages,
        private EntityManagerInterface $em,
    ) {
    }

    /** The message the person sent for this run, when it is theirs and in this chat. */
    public function incoming(ChatRunState $state): ?Message
    {
        return $this->turnMessage($state, $state->incomingMessageId, 'IN');
    }

    /**
     * @return bool false when the run has no message of its own in this chat to show the files under
     */
    public function attach(ChatRunState $state, File ...$files): bool
    {
        $shown = $this->turnMessage($state, $state->replyMessageId, 'OUT') ?? $this->incoming($state);
        if (null === $shown) {
            return false;
        }
        foreach ($files as $file) {
            $shown->addFile($file);
        }
        $this->em->flush();

        return true;
    }

    /**
     * Files the run brought in for the person (from their folder) show
     * under the person's own message, like files they attached.
     *
     * @return bool false when the run has no message of the person in this chat
     */
    public function attachToIncoming(ChatRunState $state, File ...$files): bool
    {
        $incoming = $this->incoming($state);
        if (null === $incoming) {
            return false;
        }
        foreach ($files as $file) {
            $incoming->addFile($file);
        }
        $this->em->flush();

        return true;
    }

    /** Takes a file off the messages of this run; the file itself is left to the caller. */
    public function detach(ChatRunState $state, File $file): void
    {
        foreach ([$this->turnMessage($state, $state->replyMessageId, 'OUT'), $this->incoming($state)] as $message) {
            $message?->removeFile($file);
        }
        $this->em->flush();
    }

    public static function line(File $file): string
    {
        return sprintf('- %s · file_id %d', $file->getFileName(), (int) $file->getId());
    }

    private function turnMessage(ChatRunState $state, ?int $id, string $direction): ?Message
    {
        $message = null === $id || $id <= 0 ? null : $this->messages->find($id);
        if (!$message instanceof Message
            || $message->getUserId() !== $state->userId
            || $message->getChatId() !== $state->chatId
            || $direction !== $message->getDirection()) {
            return null;
        }

        return $message;
    }
}
