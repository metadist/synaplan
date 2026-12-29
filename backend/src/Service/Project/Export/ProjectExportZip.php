<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use ZipStream\CompressionMethod;
use ZipStream\Stream\CallbackStreamWrapper;
use ZipStream\ZipStream;

/**
 * Writes the collected entries as one ZIP, piece by piece. Nothing is
 * packed: most of a project is PDFs and photos, which do not get smaller,
 * and so the size is known before the first byte.
 */
final readonly class ProjectExportZip
{
    /** What is handed on at once; the person who stopped the download is noticed in between. */
    private const PIECE_BYTES = 1048576;

    /** What a field of the first ZIP format can hold; above it the wider one of ZIP64 comes along. */
    private const MAX_32_BIT = 0xFFFFFFFF;
    private const MAX_16_BIT = 0xFFFF;

    /** The fixed lengths of the parts {@see send()} writes around the files. */
    private const LOCAL_HEADER = 30;
    private const LOCAL_MARK = 4;
    private const DIRECTORY_HEADER = 46;
    private const DIRECTORY_END = 22;
    private const DIRECTORY_END_ZIP64 = 76;

    /**
     * How long the ZIP will be. Added up here, because the library keeps an
     * object for every file while it counts, 3 KB each.
     */
    public function size(ProjectExportSpool $spool): int
    {
        $files = $offset = $directory = 0;
        foreach ($spool->entries() as $entry) {
            $name = \strlen($entry['path']);
            $wide = ($entry['size'] > self::MAX_32_BIT ? 16 : 0) + ($offset > self::MAX_32_BIT ? 8 : 0);
            $wide += $wide > 0 ? 4 : 0;
            $offset += self::LOCAL_HEADER + $name + $wide + self::LOCAL_MARK + $entry['size'];
            $directory += self::DIRECTORY_HEADER + $name + $wide;
            ++$files;
        }
        $isZip64 = $files >= self::MAX_16_BIT || $offset > self::MAX_32_BIT || $directory > self::MAX_32_BIT;

        return $offset + $directory + ($isZip64 ? self::DIRECTORY_END_ZIP64 : 0) + self::DIRECTORY_END;
    }

    /**
     * @param \Closure(string): void $send
     */
    public function send(ProjectExportSpool $spool, \Closure $send): void
    {
        $output = CallbackStreamWrapper::open(static function (string $data) use ($send): void {
            for ($at = 0, $length = \strlen($data); $at < $length; $at += self::PIECE_BYTES) {
                $send($length <= self::PIECE_BYTES ? $data : substr($data, $at, self::PIECE_BYTES));
            }
        });
        if (false === $output) {
            throw new \RuntimeException('Could not open the output of the export');
        }
        try {
            $zip = new ZipStream(
                outputStream: $output,
                defaultCompressionMethod: CompressionMethod::STORE,
                // The unpacker of macOS does not open an entry that names its size behind it.
                defaultEnableZeroHeader: false,
                sendHttpHeaders: false,
            );
            foreach ($spool->entries() as $entry) {
                $zip->addFileFromCallback(fileName: $entry['path'], callback: static fn () => $spool->open($entry), exactSize: $entry['size']);
            }
            $zip->finish();
        } finally {
            fclose($output);
        }
    }
}
