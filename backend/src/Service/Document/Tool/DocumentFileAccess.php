<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\Chat\GuestSessionService;
use App\Service\Chat\Shared\SharedChats;
use App\Service\File\ConversationFileCatalog;

/**
 * The stored files a document tool may open.
 *
 * The model names a file by its number. Whose files it may name comes from the
 * turn, never from the tool input, and an unknown person may open none.
 *
 * In a chat several people write in only the files of that chat count: what
 * somebody else wrote there must not fetch a file out of the library of the
 * person who asks.
 */
final readonly class DocumentFileAccess
{
    private const WIDGET_MESSAGE = 'WDGT';

    /** Far more than the newest files the catalog offers from a conversation. */
    private const CHAT_FILES = 200;

    public function __construct(
        private FileRepository $files,
        private UserRepository $users,
        private ConversationFileCatalog $conversationFiles,
        private MessageRepository $messages,
        private SharedChats $shared,
    ) {
    }

    /**
     * A widget visitor writes under the account of the widget's owner, so the
     * account of the message says nothing about the person.
     */
    public static function ownerOf(Message $message): ?int
    {
        $isVisitor = self::WIDGET_MESSAGE === $message->getMessageType() || 'widget' === $message->getChat()?->getSource();

        return $isVisitor || Message::personOf($message) <= 0 ? null : Message::personOf($message);
    }

    /**
     * The account this turn may name stored files of. Null when only the
     * files of the chat count: the account is shared (a widget visitor's, or
     * the one all guests use), or several people write in the chat.
     */
    public function personOf(Message $message): ?int
    {
        $owner = self::ownerOf($message);
        $person = null === $owner ? null : $this->users->find($owner);

        return $person instanceof User && !GuestSessionService::isSystemProcessor($person) && !$this->shared->countsId($this->chatOf($message)) ? $owner : null;
    }

    /**
     * The files of the chat this message belongs to.
     *
     * @return array<int, File> by file id
     */
    public function ofChat(Message $message): array
    {
        $files = [];
        foreach ($this->files->findFilesByChatId($message->getUserId(), $this->chatOf($message), self::CHAT_FILES) as $file) {
            $files[(int) $file->getId()] = $file;
        }

        return $files;
    }

    /** Null for a file of someone else just as for one that does not exist. */
    public function find(DocumentSession $session, int $fileId): ?File
    {
        if (null === $session->filesOwnerId || $fileId <= 0) {
            return null;
        }
        $person = $this->users->find($session->filesOwnerId);
        // All guests share one account.
        if (!$person instanceof User || GuestSessionService::isSystemProcessor($person)) {
            return null;
        }
        if (null !== $session->message && $this->shared->countsId($this->chatOf($session->message))) {
            return $this->ofChat($session->message)[$fileId] ?? null;
        }

        return $this->files->findOneBy(['id' => $fileId, 'userId' => $session->filesOwnerId]);
    }

    /** Where the file lies, or null when it is gone or outside the upload folder. */
    public function path(File $file): ?string
    {
        return $this->conversationFiles->absolutePath($file);
    }

    /** A step of a planned turn writes from a copy of the message that has its id but not its chat. */
    private function chatOf(Message $message): int
    {
        $chatId = (int) $message->getChatId();
        $id = $message->getId();
        if ($chatId > 0 || null === $id) {
            return $chatId;
        }
        $stored = $this->messages->find($id);

        return $stored instanceof Message && $stored->getUserId() === $message->getUserId() ? (int) $stored->getChatId() : 0;
    }
}
