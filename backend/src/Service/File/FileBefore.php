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

    /** @return self|null null when nothing is stored there, or the storage has no room for it */
    public static function keep(string $path): ?self
    {
        if (!is_file($path)) {
            return null;
        }
        $kept = dirname($path).'/.old-'.bin2hex(random_bytes(8));

        // A second name costs nothing. Not every storage has that.
        return @link($path, $kept) || @copy($path, $kept) ? new self($path, $kept) : null;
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
