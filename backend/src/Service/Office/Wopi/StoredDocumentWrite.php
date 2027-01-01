<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Entity\File;
use App\Model\EditedFileMark;
use App\Service\File\CloudFileVersion;
use App\Service\File\FileBefore;
use App\Service\File\Office\EditedFileMarks;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * For whatever writes a stored document besides the editor: a change made in
 * a chat, or a version that is restored.
 *
 * It takes the lock of a save, so neither writes over the other unseen: the
 * editor finds another version and asks. As after a save, a file that is
 * searchable, or about to be, is read again and gets its new text into the
 * index. So does one that was still to be read after an edit.
 */
final readonly class StoredDocumentWrite
{
    public function __construct(
        private WopiLockStore $locks,
        private EditedFileMarks $marks,
        private EditedFileQueue $queue,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * When the new version cannot be recorded, the file is the one before
     * again. Nobody else saves until then.
     *
     * @template T of object
     *
     * @param string           $path       where the file is stored
     * @param callable(): bool $isExpected whether the stored file is still the one the new version was made from
     * @param callable(): T    $write      the bytes, and everything that is recorded about them
     *
     * @return T|null null when it is another one by now: nothing was written
     */
    public function run(File $file, string $path, callable $isExpected, callable $write): ?object
    {
        $fileId = (int) $file->getId();
        $storedAs = $file->getFilePath();
        $isAwaited = false;
        $before = null;
        $replace = function () use ($file, $path, $storedAs, $isExpected, $write, &$isAwaited, &$before): ?object {
            // The row was looked up again: a newer version from a cloud is stored elsewhere.
            if ($storedAs !== $file->getFilePath() || !$isExpected()) {
                return null;
            }
            $mark = $this->marks->of($file->getFilePath());
            $isSearchable = true === $mark?->isSearchable || WopiFileUpdate::isSearchable($file);
            $isAwaited = null !== $mark || $isSearchable;
            $before = FileBefore::keep($path);
            if ($isAwaited) {
                // The mark comes first: whatever was read of the version before is dropped.
                if (!$this->marks->set($file->getFilePath(), new EditedFileMark(EditedFileMark::newRevision(), $isSearchable, true === $mark?->isAwaited))) {
                    throw new \RuntimeException('The storage did not take the mark of a changed document');
                }
                WopiFileUpdate::outdate($file);
            }

            return $write();
        };
        $written = $this->locks->exclusive($fileId, function () use ($file, $replace, &$before): ?object {
            try {
                $written = CloudFileVersion::locked($this->em, $file, $replace);
            } catch (\Throwable $e) {
                if (null !== $before && !$before->restore()) {
                    $this->logger->critical('A version that was not recorded is in the place of a document, the one before is kept beside it', ['file_id' => $file->getId(), 'kept' => $before->kept, 'error' => $e->getMessage()]);
                }

                throw $e;
            }
            $before?->drop();

            return $written;
        });
        if ($isAwaited) {
            $this->queue->now($fileId);
        }

        return $written;
    }
}
