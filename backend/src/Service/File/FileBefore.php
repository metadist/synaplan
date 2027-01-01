<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * A stored file as it was, for as long as its next version is not recorded
 * yet. When the database does not take the record, the file goes back to what
 * the database says about it.
 */
final readonly class FileBefore
{
    private function __construct(
        private string $path,
        private string $kept,
    ) {
    }

    /**
     * @return self|null null when nothing is stored there
     *
     * @throws \RuntimeException when the storage does not keep it: then it must not be replaced either
     */
    public static function keep(string $path): ?self
    {
        if (!is_file($path)) {
            return null;
        }
        $kept = FileHelper::besidePath($path, 'old');
        @unlink($kept);
        // A second name costs nothing. Not every storage has that.
        if (!@link($path, $kept) && !@copy($path, $kept)) {
            @unlink($kept);

            throw new \RuntimeException('The storage did not keep the version before');
        }

        return new self($path, $kept);
    }

    public function restore(): bool
    {
        $isRestored = @rename($this->kept, $this->path);
        clearstatcache(true, $this->path);

        return $isRestored;
    }

    public function drop(): void
    {
        @unlink($this->kept);
    }
}
