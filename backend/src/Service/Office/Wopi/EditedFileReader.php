<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Entity\File;
use App\Model\EditedFileMark;
use App\Repository\FileRepository;
use App\Service\File\FileFailure;
use App\Service\File\FileHelper;
use App\Service\File\FileProcessor;
use App\Service\File\FileTypeResolver;
use App\Service\File\Index\FileIndexer;
use App\Service\File\Index\IndexRequest;
use App\Service\File\Office\EditedFileMarks;
use App\Service\File\ReaderOutage;
use App\Service\RAG\VectorStorage\VectorStorageFacade;

/**
 * Reads a file again after it was changed in the editor, so that a chat it is
 * attached to knows the new version. One that was searchable becomes
 * searchable again.
 *
 * Reading takes a while, and somebody can open and save the file again
 * meanwhile. What was read is then about an older version: it is dropped, and
 * the file stays marked.
 */
final readonly class EditedFileReader
{
    public function __construct(
        private FileRepository $files,
        private WopiLockStore $locks,
        private WopiFileUpdate $updates,
        private EditedFileMarks $marks,
        private EditedFileQueue $queue,
        private FileProcessor $processor,
        private VectorStorageFacade $entries,
        private FileIndexer $indexer,
    ) {
    }

    /** @throws \RuntimeException when it has to be tried again; the file stays marked */
    public function read(int $fileId): void
    {
        $file = $this->files->find($fileId);
        if (!$file instanceof File) {
            return;
        }
        $reading = $this->locks->reading($fileId);
        if (!$reading->acquire()) {
            self::require($this->queue->soon($fileId));

            return;
        }
        try {
            $mark = $this->locks->exclusive($fileId, fn (): ?EditedFileMark => $this->begin($file, $fileId));
            if (null !== $mark && !$this->readAs($file, $fileId, $mark) && null !== $this->marks->of($file->getFilePath())) {
                // Saved again. Closing it asks for this once more, and if nobody closes it, this does.
                self::require($this->queue->whenAbandoned($fileId));
            }
        } finally {
            $reading->release();
        }
    }

    private function begin(File $file, int $fileId): ?EditedFileMark
    {
        $mark = $this->updates->refresh($file) ? $this->marks->of($file->getFilePath()) : null;
        if (null === $mark) {
            return null;
        }
        if ('' !== $this->locks->current($fileId)) {
            self::require($this->queue->whenAbandoned($fileId));

            return null;
        }
        if (WopiFileUpdate::isBeingRead($file)) {
            self::require($this->queue->soon($fileId));

            return null;
        }
        $mark = $this->withSearch($file, $mark);
        // A chat that read the text while the file was open may have read an older version.
        $this->updates->forgetText($file);

        return $mark;
    }

    /** @return bool false when the file was saved again meanwhile */
    private function readAs(File $file, int $fileId, EditedFileMark $mark): bool
    {
        $extension = FileTypeResolver::resolveExtension($file->getFileType(), $file->getFileName(), $file->getFilePath());
        [$text, $meta] = $this->processor->extractText($file->getFilePath(), $extension, $file->getUserId());
        $isEmpty = '' === trim($text);
        self::require(!$isEmpty || !ReaderOutage::in($meta));

        $mark = $this->locks->exclusive($fileId, fn (): ?EditedFileMark => $this->publish($file, $mark, $text, $isEmpty && ReaderOutage::refused($meta)));
        if (null === $mark) {
            return false;
        }
        if ($mark->isSearchable && !$isEmpty) {
            $markdown = $meta['markdown'] ?? null;
            self::require($this->indexer->index($file, new IndexRequest(
                $text,
                $file->getUserId(),
                $file->getGroupKey() ?? '',
                FileHelper::getFileTypeCode($extension),
                \is_string($markdown) && '' !== $markdown ? $markdown : null,
            ))->success);
        }

        return $this->locks->exclusive($fileId, fn (): bool => $this->finish($file, $mark));
    }

    /**
     * Not before the new text is there: until then the search finds the file
     * with the one before.
     *
     * @param bool $isLocked the document can be opened by nobody here, for instance because it has a password now
     *
     * @return EditedFileMark|null what is left to do, or null when the file was saved again meanwhile
     */
    private function publish(File $file, EditedFileMark $mark, string $text, bool $isLocked): ?EditedFileMark
    {
        if (!$this->isStillAbout($file, $mark)) {
            return null;
        }
        $mark = $this->withSearch($file, $mark);
        if ($mark->isSearchable) {
            $this->entries->deleteByFile($file->getUserId(), (int) $file->getId());
        }
        $file->setFileText($text)->setStatus('extracted')->setChunkCount(0);
        if ($mark->isSearchable && $isLocked) {
            $file->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::NO_TEXT);
        } else {
            $file->setVectorState(File::VECTOR_STATE_NONE);
        }
        $this->files->save($file, true);

        return $mark;
    }

    /** Somebody may have made the file searchable after the last save, also while it is read here. */
    private function withSearch(File $file, EditedFileMark $mark): EditedFileMark
    {
        if ($mark->isSearchable || !WopiFileUpdate::isSearchable($file)) {
            return $mark;
        }
        $mark = new EditedFileMark($mark->revision, true, $mark->isAwaited);
        // Without it, a try after this one leaves the file out of the search.
        self::require($this->marks->set($file->getFilePath(), $mark));

        return $mark;
    }

    /** A large file goes on in a run of its own from here, which says itself how it ended. */
    private function finish(File $file, EditedFileMark $mark): bool
    {
        if (!$this->isStillAbout($file, $mark)) {
            // The index took the text of the version before for the new one.
            if (null !== $this->marks->of($file->getFilePath())) {
                $this->updates->forgetText($file);
            }

            return false;
        }
        $this->marks->clear($file->getFilePath());

        return true;
    }

    private function isStillAbout(File $file, EditedFileMark $mark): bool
    {
        return $this->updates->refresh($file) && $this->marks->of($file->getFilePath())?->revision === $mark->revision;
    }

    private static function require(bool $isDone): void
    {
        if (!$isDone) {
            throw new \RuntimeException('A file changed in the office editor could not be read, indexed or queued');
        }
    }
}
