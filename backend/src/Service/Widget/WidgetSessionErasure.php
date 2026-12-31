<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\Chat;
use App\Entity\WidgetSession;
use App\Repository\VisitorUploadRepository;
use App\Service\Chat\ChatDeletionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes what a widget session holds: its chat with the messages, the files
 * uploaded in it, and what the row says about the person.
 *
 * The emptied row stays: an answer or an upload that is still on its way
 * writes to it, so a later clean-up finds what arrived. The caller decides
 * which chat is the session's own. Every step can be repeated after an
 * interruption. An answer stored while the chat is deleted waits for the
 * chat's row and then finds none, so nothing outlives the chat.
 */
final readonly class WidgetSessionErasure
{
    public const CHAT_SOURCE = 'widget';

    public function __construct(
        private ChatDeletionService $chatDeletion,
        private VisitorUploadRepository $uploads,
        private VisitorUploadDeletion $uploadDeletion,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param Chat|null $chat    the session's own chat; null when it has none
     * @param int       $ownerId the widget's owner, whose search index held uploads in earlier releases
     */
    public function erase(WidgetSession $session, ?Chat $chat, int $ownerId): void
    {
        if (null !== $chat) {
            $this->chatDeletion->deleteOwnedChat($chat->getUserId(), $chat);
        }
        $this->deleteUploads([$session], $ownerId);

        $session->forgetContent();
        $this->em->flush();
    }

    /**
     * @param array<WidgetSession> $sessions
     */
    public function deleteUploads(array $sessions, int $ownerId): void
    {
        foreach ($sessions as $session) {
            foreach ($this->uploads->ofSession((int) $session->getId()) as $upload) {
                $this->uploadDeletion->delete($upload, $ownerId);
            }
        }
    }
}
