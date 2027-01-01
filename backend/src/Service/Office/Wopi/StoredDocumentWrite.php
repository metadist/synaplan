<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Entity\File;
use App\Service\File\CloudFileVersion;
use App\Service\File\Office\EditedFileMarks;
use Doctrine\ORM\EntityManagerInterface;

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
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @template T of object
     *
     * @param callable(): bool $isExpected whether the stored file is still the one the new version was made from
     * @param callable(): T    $write      the bytes, and everything that is recorded about them
     *
     * @return T|null null when it is another one by now: nothing was written
     */
    public function run(File $file, callable $isExpected, callable $write): ?object
    {
        $fileId = (int) $file->getId();
        $isAwaited = false;
        $replace = function () use ($file, $isExpected, $write, &$isAwaited): ?object {
            if (!$isExpected()) {
                return null;
            }
            $mark = $this->marks->of($file->getFilePath());
            $isAwaited = null !== $mark;
            // The mark comes first: whatever was read of the version before is dropped.
            if (null !== $mark && !$this->marks->set($file->getFilePath(), $mark->renewed())) {
                throw new \RuntimeException('The storage did not take the mark of a changed document');
            }

            return $write();
        };
        $written = $this->locks->exclusive($fileId, fn (): ?object => CloudFileVersion::locked($this->em, $file, $replace));
        if ($isAwaited) {
            $this->queue->now($fileId);
        }

        return $written;
    }
}
