<?php

declare(strict_types=1);

namespace App\Service\Document;

use App\Entity\File;
use App\Service\Document\InFile\Workbook;
use App\Service\Document\Persist\DocumentTextProjector;
use App\Service\Document\Render\DocumentRenderer;
use App\Service\Document\Tool\DocumentSession;
use App\Service\File\FileHelper;
use App\Service\File\GeneratedDocumentStore;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\File\Office\FormulaProcess;
use App\Service\File\Office\StructuredTextExtractor;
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
        private FormulaProcess $formulas,
        private StructuredTextExtractor $extractor,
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
        try {
            match (true) {
                null !== $session->text => $session->text->saveAs($absolute),
                null !== $session->workbook => $this->writeWorkbook($session->workbook, $absolute),
                default => $this->renderer->render($session->model, $absolute),
            };
        } catch (\Throwable $e) {
            @unlink($absolute);

            throw new \RuntimeException('The document could not be written: '.$e->getMessage(), previous: $e);
        }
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
        $file->setFileText($session->text?->plain() ?? $this->shown($session, $absolute) ?? $this->projector->project($session->model));
        $file->setStatus('generated');
        $file->setSource('generated');
        $file->setOriginKind('document');
        $file->setEphemeral($ephemeral);
        $this->em->persist($file);
        $this->em->flush();
        if ($session->isInFile()) {
            // For a file of our own model the first version in the history does this.
            $this->thumbnails?->dispatchIfNeeded($file);
        }

        return $file;
    }

    /** A changed upload is read like an upload: the next turn sees what its formulas show. */
    private function shown(DocumentSession $session, string $absolute): ?string
    {
        return null === $session->workbook ? null : $this->extractor->extract($absolute, $session->format());
    }

    /** With the new results of its formulas, for everything that shows a workbook without calculating it. */
    private function writeWorkbook(Workbook $workbook, string $absolute): void
    {
        $workbook->saveAs($absolute);
        $workbook->takeResults($this->formulas->changedResults($workbook->path(), $absolute));
        $workbook->saveAs($absolute);
    }
}
