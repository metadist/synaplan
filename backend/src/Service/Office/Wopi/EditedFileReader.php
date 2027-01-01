<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Entity\File;
use App\Model\EditedFileMark;
use App\Repository\FileRepository;
use App\Service\File\FileHelper;
use App\Service\File\FileProcessor;
use App\Service\File\FileTypeResolver;
use App\Service\File\Index\FileIndexer;
use App\Service\File\Index\IndexRequest;
use App\Service\File\Office\EditedFileMarks;
use App\Service\File\ReaderOutage;
use App\Service\Multitask\Execution\InputFileText;
use App\Service\RAG\VectorStorage\VectorStorageFacade;

/**
 * Reads a file again after it was changed in the editor. One that was
 * searchable becomes searchable again, and every other one gets its text back,
 * so that a chat it is attached to knows the new version.
 *
 * Somebody can open and save the file again while it is read. What was read
 * then is about an older version, and the file stays marked.
 */
final readonly class EditedFileReader
{
    /** A process that reads a file for longer than this has died. */
    private const READING_SECONDS = 900;

    public function __construct(
        private FileRepository $files,
        private WopiLockStore $locks,
        private WopiFileUpdate $updates,
        private EditedFileMarks $marks,
        private EditedFileQueue $queue,
        private InputFileText $texts,
        private FileProcessor $processor,
        private VectorStorageFacade $entries,
        private FileIndexer $indexer,
    ) {
    }

    /** @throws \RuntimeException when nobody could read or index it just now; the file stays marked */
    public function read(int $fileId): void
    {
        $file = $this->files->find($fileId);
        $mark = $file instanceof File ? $this->locks->exclusive($fileId, fn (): ?EditedFileMark => $this->begin($file, $fileId)) : null;
        if (!$file instanceof File || null === $mark) {
            return;
        }
        $isOutdatedCopy = $file->isStale();
        if (!($mark->isSearchable ? $this->index($file) : null !== $this->texts->read($file))) {
            throw new \RuntimeException('A file changed in the office editor could not be read');
        }
        if (!$this->locks->exclusive($fileId, fn (): bool => $this->finish($file, $mark, $isOutdatedCopy))) {
            $this->queue->whenAbandoned($fileId);
        }
    }

    private function begin(File $file, int $fileId): ?EditedFileMark
    {
        $mark = $this->updates->refresh($file) ? $this->marks->of($file->getFilePath()) : null;
        if (null === $mark) {
            return null;
        }
        if ('' !== $this->locks->current($fileId)) {
            // Opened again. Closing it asks for this once more, and if nobody closes it, this does.
            $this->queue->whenAbandoned($fileId);

            return null;
        }
        if ('extracting' === $file->getStatus() && $file->getUpdatedAt() > time() - self::READING_SECONDS) {
            $this->queue->soon($fileId);

            return null;
        }
        // A chat that read the text while the file was open may have read an older version.
        $this->updates->forgetText($file);

        return $mark;
    }

    private function index(File $file): bool
    {
        $extension = FileTypeResolver::resolveExtension($file->getFileType(), $file->getFileName(), $file->getFilePath());
        [$text, $meta] = $this->processor->extractText($file->getFilePath(), $extension, $file->getUserId());
        $isEmpty = '' === trim($text);
        if ($isEmpty && ReaderOutage::in($meta)) {
            return false;
        }
        // Not before the new text is there: until then the search finds the one before.
        $this->entries->deleteByFile($file->getUserId(), (int) $file->getId());
        $file->setFileText($text)->setStatus('extracted')->setVectorState(File::VECTOR_STATE_NONE)->setChunkCount(0);
        $this->files->save($file);
        if ($isEmpty) {
            // Somebody emptied the document, so there is nothing to find.
            return true;
        }
        $markdown = $meta['markdown'] ?? null;

        return $this->indexer->index($file, new IndexRequest(
            $text,
            $file->getUserId(),
            $file->getGroupKey() ?? '',
            FileHelper::getFileTypeCode($extension),
            \is_string($markdown) && '' !== $markdown ? $markdown : null,
        ))->success;
    }

    /** @return bool false when the file was saved again meanwhile */
    private function finish(File $file, EditedFileMark $mark, bool $isOutdatedCopy): bool
    {
        $path = $file->getFilePath();
        $now = $this->marks->of($path);
        if (null !== $now && $now->revision !== $mark->revision) {
            if ($this->updates->refresh($file)) {
                $this->updates->forgetText($file);
            }

            return false;
        }
        if ($isOutdatedCopy && !$file->isStale()) {
            // Reading the copy again did not fetch what changed at its source.
            $this->files->save($file->setStale(true), true);
        }
        $this->marks->clear($path);

        return true;
    }
}
