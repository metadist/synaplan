<?php

declare(strict_types=1);

namespace App\Service\Voice;

use App\Entity\Message;
use App\Entity\User;
use App\Repository\FileRepository;
use Psr\Log\LoggerInterface;

/**
 * Puts the files of a typed message on that message, the way a typed chat
 * turn does. The ids come from the person's browser through the sidecar, so
 * only a file that person owns is attached; any other id is left out.
 */
final readonly class VoiceLiveAttachments
{
    public function __construct(
        private FileRepository $files,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<int> $fileIds
     *
     * @return int how many files the message carries now
     */
    public function attach(Message $message, User $user, array $fileIds, bool $incognito): int
    {
        $userId = $user->getId();
        if ([] === $fileIds || null === $userId) {
            return 0;
        }

        $owned = $this->files->findByUserAndIds($userId, $fileIds);
        foreach ($owned as $file) {
            $message->addFile($file);
            $file->keepAfterChatSend($incognito);
        }
        $attached = count($owned);
        if ($attached < count($fileIds)) {
            $this->logger->warning('Live voice: a file id is not available to the caller, not attached', [
                'user_id' => $userId,
                'asked' => count($fileIds),
                'attached' => $attached,
            ]);
        }
        if (0 === $attached) {
            return 0;
        }

        // Legacy file flag.
        $message->setFile($attached);
        if (!$incognito) {
            $this->files->flush();
        }

        return $attached;
    }
}
