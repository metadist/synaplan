<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use App\Repository\FileRepository;
use App\Repository\FolderFileQuery;
use App\Service\Document\Persist\DocumentRevisionService;
use App\Service\Iam\KnowledgeFolderShareCleanup;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a knowledge folder: every file stored under its group key, then any
 * vector chunks still labeled with that key.
 *
 * Folders are not rows. The Sources grid also lists a group when only the
 * vector index still mentions it (the files themselves are already gone).
 * Deleting the files alone leaves that index behind, so the tile comes back
 * on the next reload. The group-key sweep is what actually removes the folder.
 */
final readonly class FileGroupDeletionService
{
    /**
     * Removing a file loads it with its text, which can be megabytes, and a
     * folder holds any number of files: only this many are held at a time.
     */
    private const BATCH = 25;

    public function __construct(
        private FileRepository $fileRepository,
        private FolderFileQuery $folder,
        private FileStorageService $storageService,
        private DocumentRevisionService $documentRevisionService,
        private VectorStorageFacade $vectorStorageFacade,
        private KnowledgeFolderShareCleanup $folderShareCleanup,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{deletedFiles: int, deletedChunks: int}
     */
    public function deleteGroup(int $userId, string $groupKey): array
    {
        $deletedFiles = 0;
        foreach (array_chunk($this->folder->ids($userId, $groupKey), self::BATCH) as $ids) {
            $deletedFiles += $this->deleteBatch($userId, $this->fileRepository->findBy(['id' => $ids, 'userId' => $userId, 'groupKey' => $groupKey]));
        }

        $deletedChunks = $this->vectorStorageFacade->deleteByGroupKey($userId, $groupKey);
        $this->folderShareCleanup->forgetIfEmpty($userId, $groupKey);

        return [
            'deletedFiles' => $deletedFiles,
            'deletedChunks' => $deletedChunks,
        ];
    }

    /**
     * Deletes one file of the account with its revisions, index entries and
     * stored bytes, the same way a whole group is deleted.
     */
    public function deleteFile(int $userId, File $file): void
    {
        $this->deleteBatch($userId, [$file]);
    }

    /**
     * The rows go last and together: while they are there, a deletion that
     * was interrupted can be repeated, and nothing stays behind unseen.
     *
     * @param array<File> $files
     */
    private function deleteBatch(int $userId, array $files): int
    {
        if ([] === $files) {
            return 0;
        }
        $ids = array_values(array_filter(array_map(static fn (File $file): ?int => $file->getId(), $files)));
        if ([] !== $ids) {
            $this->vectorStorageFacade->deleteByFiles($userId, $ids);
        }
        foreach ($files as $file) {
            if ('' !== $file->getFilePath()) {
                $this->storageService->deleteFile($file->getFilePath());
            }
        }
        $this->em->wrapInTransaction(function () use ($files): void {
            foreach ($files as $file) {
                $this->documentRevisionService->deleteForFile($file);
            }
            $this->fileRepository->delete(...$files);
        });

        return \count($files);
    }
}
