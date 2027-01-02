<?php

declare(strict_types=1);

namespace App\Service\Document;

use App\Entity\File;
use App\Service\Document\Persist\DocumentTextProjector;
use App\Service\Document\Render\DocumentRenderer;
use App\Service\Document\Tool\DocumentSession;
use App\Service\File\FileHelper;
use App\Service\File\GeneratedDocumentStore;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\File\StoredDocumentName;
use App\Service\File\UserUploadPathBuilder;
use Doctrine\ORM\EntityManagerInterface;

/** Stores what the document tools made or changed as a new file of the person. */
final readonly class DocumentCopyStore
{
    public function __construct(
        private UserUploadPathBuilder $paths,
        private DocumentRenderer $renderer,
        private DocumentTextProjector $projector,
        private EntityManagerInterface $em,
        private string $uploadDir,
        private ?DocumentThumbnailDispatcher $thumbnails = null,
    ) {
    }

    /** @throws \RuntimeException when the file cannot be written */
    public function store(DocumentSession $session, int $userId, string $filename, bool $ephemeral): ?File
    {
        $format = $session->format();
        $relative = $this->paths->buildUserBaseRelativePath($userId).'/'.date('Y').'/'.date('m').'/'.StoredDocumentName::build($filename, $format);
        $absolute = $this->uploadDir.'/'.$relative;
        if (!FileHelper::ensureParentDirectory($absolute)) {
            return null;
        }
        $inFile = $session->text;
        null === $inFile ? $this->renderer->render($session->model, $absolute) : $inFile->saveAs($absolute);
        FileHelper::setFilePermissions($absolute);
        $size = filesize($absolute);
        if (false === $size) {
            return null;
        }
        $file = new File();
        $file->setUserId($userId);
        $file->setFilePath($relative);
        $file->setFileType($format);
        $file->setFileName($filename);
        $file->setFileSize($size);
        $file->setFileMime(GeneratedDocumentStore::mimeTypeForExtension($format));
        $file->setFileText(null === $inFile ? $this->projector->project($session->model) : $inFile->plain());
        $file->setStatus('generated');
        $file->setSource('generated');
        $file->setOriginKind('document');
        $file->setEphemeral($ephemeral);
        $this->em->persist($file);
        $this->em->flush();
        if (null !== $inFile) {
            // For a file of our own model the first version in the history does this.
            $this->thumbnails?->dispatchIfNeeded($file);
        }

        return $file;
    }
}
