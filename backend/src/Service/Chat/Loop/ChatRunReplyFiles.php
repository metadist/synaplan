<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * A file a tool of the run made shows under the run's answer, and later
 * tools find it in the chat by its ID.
 *
 * An incognito run has no stored message: its files stay ephemeral, run
 * out with its session, and only the session lists them
 * ({@see IncognitoSessions}).
 */
final readonly class ChatRunReplyFiles
{
    public function __construct(
        private MessageRepository $messages,
        private EntityManagerInterface $em,
        private IncognitoSessions $incognito,
        private ClockInterface $clock,
    ) {
    }

    /** The message the person sent for this run, when it is theirs and in this chat. */
    public function incoming(ChatRunState $state): ?Message
    {
        if (null !== $state->incognito) {
            return self::transient($state);
        }

        return $this->turnMessage($state, $state->incomingMessageId, 'IN');
    }

    /** Files of an incognito run, ephemeral and the session's own. */
    public function keepIncognito(ChatRunState $state, File ...$files): void
    {
        if (null === $state->incognito) {
            return;
        }
        $expires = $this->clock->now()->getTimestamp() + IncognitoSessions::LIFETIME_SECONDS;
        foreach ($files as $file) {
            if ($file->getUserId() !== $state->userId) {
                continue;
            }
            $file->setEphemeral(true);
            $file->setExpiresAt($expires);
        }
        $this->em->flush();
        foreach ($files as $file) {
            if ($file->getUserId() === $state->userId) {
                $this->incognito->addFile($state->incognito, (int) $file->getId());
            }
        }
    }

    /**
     * @return bool false when the run has no message of its own in this chat to show the files under
     */
    public function attach(ChatRunState $state, File ...$files): bool
    {
        if (null !== $state->incognito) {
            $this->keepIncognito($state, ...$files);
            foreach ($files as $file) {
                $id = (int) $file->getId();
                if ($file->getUserId() === $state->userId && !\in_array($id, $state->shown, true)) {
                    $state->shown[] = $id;
                }
            }

            return true;
        }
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
        if (null !== $state->incognito) {
            $this->keepIncognito($state, ...$files);

            return true;
        }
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
        if (null !== $state->incognito) {
            $state->shown = array_values(array_diff($state->shown, [(int) $file->getId()]));

            return;
        }
        foreach ([$this->turnMessage($state, $state->replyMessageId, 'OUT'), $this->incoming($state)] as $message) {
            $message?->removeFile($file);
        }
        $this->em->flush();
    }

    public static function line(File $file): string
    {
        return sprintf('- %s · file_id %d', $file->getFileName(), (int) $file->getId());
    }

    /**
     * The person's message of an incognito run as the file stores need it:
     * never stored, without an ID or a chat.
     */
    private static function transient(ChatRunState $state): Message
    {
        $message = new Message();
        $message->setUserId($state->userId);
        $message->setTrackingId(0);
        $message->setProviderIndex('WEB');
        $message->setUnixTimestamp($state->updatedAt());
        $message->setDateTime(date('YmdHis', $state->updatedAt()));
        $message->setMessageType('WEB');
        $message->setFile(0);
        $message->setTopic('CHAT');
        $message->setLanguage($state->locale);
        $message->setText('');
        $message->setDirection('IN');
        $message->setStatus('processing');

        return $message;
    }

    private function turnMessage(ChatRunState $state, ?int $id, string $direction): ?Message
    {
        $message = null === $id || $id <= 0 ? null : $this->messages->find($id);
        if (!$message instanceof Message
            || Message::personOf($message) !== $state->userId
            || $message->getChatId() !== $state->chatId
            || $direction !== $message->getDirection()) {
            return null;
        }

        return $message;
    }
}
