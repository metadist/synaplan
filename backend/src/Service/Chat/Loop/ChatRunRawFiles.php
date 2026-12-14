<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Service\File\FileStorageService;
use App\Service\Project\File\ProjectFileIntake;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * A file a tool of the run writes as it is (a calendar file), stored like
 * every file the AI makes: under the run's answer, in the chat's project,
 * and found later by its ID.
 */
final readonly class ChatRunRawFiles
{
    public function __construct(
        private FileStorageService $storage,
        private EntityManagerInterface $em,
        private ChatRunReplyFiles $reply,
        private LoggerInterface $logger,
        private ?ProjectFileIntake $projectFiles = null,
    ) {
    }

    /** @return File|null the stored file, or null when it could not be written */
    public function store(ChatRunState $state, string $content, string $fileName, string $extension, string $mime): ?File
    {
        $stored = $this->storage->storeRawContent($content, $state->userId, $fileName, $mime);
        if (!$stored['success'] || '' === $stored['path']) {
            $this->logger->warning('ChatRunRawFiles: the file could not be written', ['run' => $state->runId, 'error' => $stored['error']]);

            return null;
        }

        $file = new File();
        $file->setUserId($state->userId);
        $file->setFilePath($stored['path']);
        $file->setFileType($extension);
        $file->setFileName($fileName);
        $file->setFileSize($stored['size']);
        $file->setFileMime($mime);
        $file->setFileText($content);
        $file->setStatus('generated');
        $file->setSource('generated');
        $file->setOriginKind('document');
        $this->em->persist($file);
        $this->em->flush();

        $this->reply->attach($state, $file);
        $this->projectFiles?->made($file, $state->replyMessageId ?? $state->incomingMessageId);
        $state->made[] = (int) $file->getId();

        return $file;
    }
}
