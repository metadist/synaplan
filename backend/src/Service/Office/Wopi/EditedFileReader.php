<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Entity\File;
use App\Model\EditedFileMark;
use App\Repository\FileRepository;
use App\Service\File\CloudFileVersion;
use App\Service\File\FileFailure;
use App\Service\File\FileHelper;
use App\Service\File\FileProcessor;
use App\Service\File\FileTypeResolver;
use App\Service\File\Index\FileIndexer;
use App\Service\File\Index\IndexRequest;
use App\Service\File\Office\EditedFileMarks;
use App\Service\File\ReaderOutage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;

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
        private FileIndexer $indexer,
        private EntityManagerInterface $em,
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
            $mark = $this->alone($file, $fileId, fn (): ?EditedFileMark => $this->begin($file, $fileId));
            if (null !== $mark && !$this->readAs($file, $fileId, $mark) && null !== $this->marks->of($file->getFilePath())) {
                // Saved again. Closing it asks for this once more, and if nobody closes it, this does.
                self::require($this->queue->whenAbandoned($fileId));
            }
        } finally {
            $reading->release();
        }
    }

    /**
     * The row is as it is stored, and stays so until the work is done: the
     * editor waits for its lock, and an upload that replaces the file for the
     * one of the row.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T|null null also when the file was deleted
     */
    private function alone(File $file, int $fileId, callable $work): mixed
    {
        try {
            return $this->locks->exclusive($fileId, fn (): mixed => CloudFileVersion::locked($this->em, $file, $work));
        } catch (EntityNotFoundException) {
            return null;
        }
    }

    private function begin(File $file, int $fileId): ?EditedFileMark
    {
        $mark = $this->marks->of($file->getFilePath());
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

        $mark = $this->alone($file, $fileId, fn (): ?EditedFileMark => $this->publish($file, $mark, $text, ReaderOutage::refused($meta)));
        if (null === $mark) {
            return false;
        }
        if ($mark->isSearchable && $isEmpty) {
            self::require($this->indexer->clear($file, fn (): bool => $this->isStillAbout($file, $mark)));
        } elseif ($mark->isSearchable) {
            $markdown = $meta['markdown'] ?? null;
            self::require($this->indexer->index($file, new IndexRequest(
                $text,
                $file->getUserId(),
                $file->getGroupKey() ?? '',
                FileHelper::getFileTypeCode($extension),
                \is_string($markdown) && '' !== $markdown ? $markdown : null,
            ))->success);
        }

        return true === $this->alone($file, $fileId, fn (): bool => $this->finish($file, $mark));
    }

    /**
     * The entries of the text before are not touched here: who puts the new one
     * into the index deletes them, and holds the lock of the index for it.
     *
     * @return EditedFileMark|null what is left to do, or null when the file was saved again meanwhile
     */
    private function publish(File $file, EditedFileMark $mark, string $text, bool $wasRefused): ?EditedFileMark
    {
        if (!$this->isStillAbout($file, $mark)) {
            return null;
        }
        $mark = $this->withSearch($file, $mark);
        $file->setFileText($text)->setStatus('extracted')->setChunkCount(0);
        if ($mark->isSearchable && '' === trim($text)) {
            // Nothing is written in it, or nobody can open it any more (a password). The next version with a text is searchable again.
            $file->setVectorState(File::VECTOR_STATE_FAILED, $wasRefused ? FileFailure::NO_TEXT : FileFailure::EMPTY_DOCUMENT);
        } else {
            $file->setVectorState(File::VECTOR_STATE_NONE);
        }
        $this->em->flush();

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
        return $this->marks->of($file->getFilePath())?->revision === $mark->revision;
    }

    private static function require(bool $isDone): void
    {
        if (!$isDone) {
            throw new \RuntimeException('A file changed in the office editor could not be read, indexed or queued');
        }
    }
}
