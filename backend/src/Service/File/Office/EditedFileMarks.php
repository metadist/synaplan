<?php

declare(strict_types=1);

namespace App\Service\File\Office;

use App\Model\EditedFileMark;
use App\Service\File\FileHelper;
use App\Service\File\FileStorageService;

/**
 * Remembers that a file was saved from the office editor and not read since.
 * The status of the file cannot say it: a chat that uses the file changes it,
 * and a file that was only uploaded has the same one.
 *
 * The mark is next to the stored file, on the storage every node sees. Whatever
 * deletes or replaces the stored file takes it along
 * ({@see FileStorageService::deleteFile()}).
 */
final readonly class EditedFileMarks
{
    private const ENDING = '.edited.json';
    private const MAX_NAME_BYTES = 240;

    public function __construct(private string $uploadDir)
    {
    }

    public function of(string $filePath): ?EditedFileMark
    {
        $json = '' === $filePath ? false : @file_get_contents($this->path($filePath));

        return \is_string($json) ? EditedFileMark::fromJson($json) : null;
    }

    /** @return bool false when the storage does not take it */
    public function set(string $filePath, EditedFileMark $mark): bool
    {
        return '' !== $filePath && FileHelper::replaceFile($this->path($filePath), $mark->toJson());
    }

    public function clear(string $filePath): void
    {
        if ('' !== $filePath) {
            @unlink($this->path($filePath));
        }
    }

    public static function relativePath(string $filePath): string
    {
        $name = basename($filePath);

        // A name can fill what the storage takes.
        return (\strlen($name) > self::MAX_NAME_BYTES ? \dirname($filePath).'/'.sha1($name) : $filePath).self::ENDING;
    }

    private function path(string $filePath): string
    {
        return $this->uploadDir.'/'.ltrim(self::relativePath($filePath), '/');
    }
}
