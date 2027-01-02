<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Entity\File;
use App\Service\File\CloudFileVersion;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;

/**
 * For whatever reads a stored file on its own account and keeps the text.
 *
 * Reading takes a while, and somebody can save the file in the editor and
 * close it meanwhile. {@see EditedFileReader} may then have stored the text of
 * the new version already, and what was read here is about the one before. So
 * it is stored under the lock of a save, and only when the bytes are still
 * those that were read. The row is locked and looked up for it: a newer
 * version from a cloud takes only that lock, and is stored in another place.
 */
final readonly class StoredDocumentReading
{
    /** Somebody who saves all the time must not keep this going. */
    private const READS = 3;

    public function __construct(
        private WopiLockStore $locks,
        private WopiFileUpdate $updates,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T     $read  reads the file where it is stored at that moment
     * @param callable(T): void $store writes what was read into the row
     *
     * @return bool false when it was not stored: the file has the text of a newer version, or changed each time it was read
     */
    public function run(File $file, callable $read, callable $store): bool
    {
        for ($reads = 1; $reads <= self::READS; ++$reads) {
            [$path, $version] = [$file->getFilePath(), $this->updates->stampOf($file)];
            $found = $read();
            $publish = function () use ($file, $path, $version, $found, $store): bool {
                if ($file->getFilePath() !== $path || $this->updates->stampOf($file) !== $version) {
                    return false;
                }
                $store($found);

                return true;
            };
            try {
                if ($this->locks->exclusive((int) $file->getId(), fn (): bool => CloudFileVersion::locked($this->em, $file, $publish))) {
                    return true;
                }
            } catch (EntityNotFoundException) {
                return false;
            }
            if (!$this->updates->refresh($file) || '' !== trim($file->getFileText())) {
                return false;
            }
        }

        return false;
    }
}
