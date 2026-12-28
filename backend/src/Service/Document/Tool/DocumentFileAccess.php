<?php

declare(strict_types=1);

namespace App\Service\Document\Tool;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\UserRepository;
use App\Service\Chat\GuestSessionService;
use App\Service\File\ConversationFileCatalog;

/**
 * The stored files a document tool may open.
 *
 * The model names a file by its number. Whose files it may name comes from the
 * turn, never from the tool input, and an unknown person may open none.
 */
final readonly class DocumentFileAccess
{
    private const WIDGET_MESSAGE = 'WDGT';

    public function __construct(
        private FileRepository $files,
        private UserRepository $users,
        private ConversationFileCatalog $conversationFiles,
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
     * The account this turn may name stored files of. Null when the account
     * is shared: a widget visitor's, or the one all guests use.
     */
    public function personOf(Message $message): ?int
    {
        $owner = self::ownerOf($message);
        $person = null === $owner ? null : $this->users->find($owner);

        return $person instanceof User && !GuestSessionService::isSystemProcessor($person) ? $owner : null;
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

        return $this->files->findOneBy(['id' => $fileId, 'userId' => $session->filesOwnerId]);
    }

    /** Where the file lies, or null when it is gone or outside the upload folder. */
    public function path(File $file): ?string
    {
        return $this->conversationFiles->absolutePath($file);
    }
}
