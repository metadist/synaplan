<?php

declare(strict_types=1);

namespace App\Service\Document\Persist;

use App\Entity\DocumentRevision;
use App\Entity\File;
use App\Repository\DocumentRevisionRepository;
use App\Service\Document\DocumentToolsConfig;
use App\Service\Document\Model\DeckModel;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Model\WordModel;
use App\Service\Document\Render\DocumentRenderer;
use App\Service\Document\Serializer\DocumentModelSerializer;
use App\Service\File\FileBefore;
use App\Service\File\FileHelper;
use App\Service\File\Office\DocumentExportService;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\Office\Wopi\StoredDocumentWrite;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DocumentRevisionService
{
    public function __construct(
        private DocumentRevisionRepository $revisions,
        private DocumentModelSerializer $serializer,
        private DocumentTextProjector $projector,
        private DocumentRenderer $renderer,
        private DocumentToolsConfig $config,
        private EntityManagerInterface $em,
        private StoredDocumentWrite $writes,
        private string $uploadDir,
        private ?DocumentThumbnailDispatcher $thumbnails = null,
    ) {
    }

    public function latestFor(File $file): ?DocumentRevision
    {
        return $this->revisions->latestForFile((int) $file->getId());
    }

    /**
     * @return list<DocumentRevision>
     */
    public function listFor(File $file): array
    {
        return $this->revisions->listForFile((int) $file->getId());
    }

    public function append(
        File $file,
        SpreadsheetModel|WordModel|DeckModel $model,
        string $summary,
        string $source = DocumentRevision::SOURCE_MODEL,
    ): DocumentRevision {
        $revision = $this->record($file, $model, $summary, $source);
        $this->thumbnails?->dispatchIfNeeded($file);

        return $revision;
    }

    private function record(File $file, SpreadsheetModel|WordModel|DeckModel $model, string $summary, string $source): DocumentRevision
    {
        $latest = $this->latestFor($file);
        $version = (null === $latest ? 0 : $latest->getVersion()) + 1;
        $json = $this->serializer->encode($model);

        $revision = new DocumentRevision();
        $revision->setFileId((int) $file->getId());
        $revision->setUserId($file->getUserId());
        $revision->setVersion($version);
        $revision->setSchemaVersion(1);
        $revision->setModel($json);
        $revision->setSummary($summary);
        $revision->setSource($source);
        $revision->setBinarySha($this->currentBinarySha($file));
        $revision->setCreated(time());
        $this->em->persist($revision);
        $this->em->flush();

        $file->setFileText($this->projector->project($model));
        $this->dropThumbnail($file);
        $this->em->flush();
        $this->invalidateExportCache($file);

        $keep = $this->config->keepRevisions();
        $all = $this->revisions->listForFile((int) $file->getId());
        if (count($all) > $keep) {
            $keepVersions = array_map(
                static fn (DocumentRevision $row): int => $row->getVersion(),
                array_slice($all, 0, $keep),
            );
            $this->revisions->pruneExcept((int) $file->getId(), $keepVersions);
        }

        return $revision;
    }

    public function restore(File $file, int $version): ?File
    {
        $revision = $this->revisions->findVersion((int) $file->getId(), $version);
        if (null === $revision || $revision->getUserId() !== $file->getUserId()) {
            return null;
        }
        $model = $this->serializer->decode($revision->getModel());
        if (null === $this->absolutePath($file)) {
            return null;
        }
        $this->write($file, $model, 'Restored version '.$version);

        return $file;
    }

    public function deleteForFile(File $file): void
    {
        $this->revisions->deleteForFile((int) $file->getId());
    }

    public function currentBinarySha(File $file): ?string
    {
        $path = $this->absolutePath($file);
        if (null === $path || !is_file($path)) {
            return null;
        }

        return hash_file('sha256', $path) ?: null;
    }

    /**
     * Puts a new version in the place of the stored one and records it.
     * Nobody saves in the editor in between, so the record is about exactly
     * these bytes.
     *
     * @param string|null $openedSha the bytes the new version was made from; without them it replaces whatever is stored
     *
     * @return DocumentRevision|null null when something else is stored by now: nothing was written
     */
    public function write(File $file, SpreadsheetModel|WordModel|DeckModel $model, string $summary, ?string $openedSha = null): ?DocumentRevision
    {
        $before = null;
        try {
            $revision = $this->writes->run(
                $file,
                fn (): bool => null === $openedSha || $openedSha === $this->currentBinarySha($file),
                function () use ($file, $model, $summary, &$before): DocumentRevision {
                    $absolute = $this->absolutePath($file) ?? throw new \RuntimeException('File has no on-disk path');
                    $before = FileBefore::keep($absolute);
                    $this->render($model, $absolute);
                    $file->setFileSize((int) filesize($absolute));
                    $this->advanceUpdatedAt($file);

                    return $this->record($file, $model, $summary, DocumentRevision::SOURCE_MODEL);
                },
            );
        } catch (\Throwable $e) {
            $before?->restore();

            throw $e;
        } finally {
            $before?->drop();
        }
        if (null !== $revision) {
            $this->thumbnails?->dispatchIfNeeded($file);
        }

        return $revision;
    }

    /** Beside the stored file first: somebody may read that one at this moment, and a version that could not be made is none. */
    private function render(SpreadsheetModel|WordModel|DeckModel $model, string $absolute): void
    {
        $isReplaced = FileHelper::ensureParentDirectory($absolute) && FileHelper::replaceBy($absolute, function (string $temporary) use ($model): bool {
            $this->renderer->render($model, $temporary);
            FileHelper::setFilePermissions($temporary);

            return is_file($temporary);
        });
        if (!$isReplaced) {
            throw new \RuntimeException('The storage did not take the new version of a document');
        }
    }

    private function advanceUpdatedAt(File $file): void
    {
        $now = time();
        $file->setUpdatedAt($now > $file->getUpdatedAt() ? $now : $file->getUpdatedAt() + 1);
    }

    private function dropThumbnail(File $file): void
    {
        $relative = $file->getThumbPath();
        if (is_string($relative) && '' !== $relative) {
            $path = $this->uploadDir.'/'.ltrim($relative, '/');
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $file->setThumbPath(null);
    }

    private function absolutePath(File $file): ?string
    {
        $relative = $file->getFilePath();
        if ('' === $relative) {
            return null;
        }

        return $this->uploadDir.'/'.ltrim($relative, '/');
    }

    private function invalidateExportCache(File $file): void
    {
        foreach (DocumentExportService::cachedRelativePaths($file->getFilePath()) as $relative) {
            $export = $this->uploadDir.'/'.ltrim($relative, '/');
            if (is_file($export)) {
                @unlink($export);
            }
        }
    }
}
