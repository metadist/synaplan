<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Entity\File;

/**
 * For whatever reads a stored file on its own account and keeps the text.
 *
 * Reading takes a while, and somebody can save the file in the editor and
 * close it meanwhile. {@see EditedFileReader} may then have stored the text of
 * the new version already, and what was read here is about the one before. So
 * it is stored under the lock of a save, and only when the bytes are still
 * those that were read.
 */
final readonly class StoredDocumentReading
{
    /** Somebody who saves all the time must not keep this going. */
    private const READS = 3;

    public function __construct(
        private WopiLockStore $locks,
        private WopiFileUpdate $updates,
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
            $version = $this->updates->version($file);
            $found = $read();
            $isStored = $this->locks->exclusive((int) $file->getId(), function () use ($file, $version, $found, $store): bool {
                if ($this->updates->version($file) !== $version) {
                    return false;
                }
                $store($found);

                return true;
            });
            if ($isStored) {
                return true;
            }
            if (!$this->updates->refresh($file) || '' !== trim($file->getFileText())) {
                return false;
            }
        }

        return false;
    }
}
