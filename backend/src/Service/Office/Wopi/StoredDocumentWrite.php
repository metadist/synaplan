<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Entity\File;
use App\Service\File\Office\EditedFileMarks;

/**
 * For whatever writes a stored document besides the editor: a change made in
 * a chat, or a version that is restored.
 *
 * It takes the lock of a save, so neither writes over the other unseen: the
 * editor finds another version and asks. A file that was still to be read
 * after an edit is read as it is now.
 */
final readonly class StoredDocumentWrite
{
    public function __construct(
        private WopiLockStore $locks,
        private EditedFileMarks $marks,
        private EditedFileQueue $queue,
    ) {
    }

    /** @param callable(): void $write */
    public function run(File $file, callable $write): void
    {
        $fileId = (int) $file->getId();
        $isAwaited = $this->locks->exclusive($fileId, function () use ($file, $write): bool {
            $mark = $this->marks->of($file->getFilePath());
            if (null !== $mark) {
                // The mark comes first: whatever was read of the version before is dropped.
                $this->marks->set($file->getFilePath(), $mark->renewed());
            }
            $write();

            return null !== $mark;
        });
        if ($isAwaited) {
            $this->queue->now($fileId);
        }
    }
}
