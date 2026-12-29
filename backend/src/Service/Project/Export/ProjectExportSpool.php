<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

/**
 * What goes into one ZIP, collected before the first byte is sent: the
 * texts written out of the database, and where the uploaded files lie. All
 * of it is on disk, a project has no limit. So the size of the ZIP is known
 * when the download starts, a failure is a proper answer instead of half a
 * file, and a slow download holds no database connection.
 */
final class ProjectExportSpool
{
    private const IN_MEMORY_BYTES = 262144;

    /** @var resource the texts, one behind the other */
    private $texts;

    /** @var resource one JSON line per entry */
    private $index;

    private int $offset = 0;

    public function __construct()
    {
        $this->texts = self::temporary();
        $this->index = self::temporary();
    }

    /**
     * @return resource a stream that is kept on disk once it grows
     */
    public static function temporary()
    {
        $stream = fopen('php://temp/maxmemory:'.self::IN_MEMORY_BYTES, 'w+');
        if (false === $stream) {
            throw new \RuntimeException('Could not open a temporary file for the export');
        }

        return $stream;
    }

    /**
     * @param resource $stream
     *
     * @throws \RuntimeException when the disk is full; a part that is cut must not go out as a whole one
     */
    public static function put($stream, string $text): void
    {
        if (\strlen($text) !== fwrite($stream, $text)) {
            throw new \RuntimeException('Could not keep a part of the export');
        }
    }

    /**
     * Takes over everything the stream holds and closes it.
     *
     * @param resource $stream
     */
    public function add(string $path, $stream): void
    {
        rewind($stream);
        $size = stream_copy_to_stream($stream, $this->texts);
        if (false === $size || $size !== ftell($stream)) {
            throw new \RuntimeException('Could not keep a part of the export');
        }
        fclose($stream);
        $this->entry(['path' => $path, 'size' => $size, 'offset' => $this->offset]);
        $this->offset += $size;
    }

    public function addText(string $path, string $text): void
    {
        $stream = self::temporary();
        self::put($stream, $text);
        $this->add($path, $stream);
    }

    /**
     * An uploaded file; it is read when it is sent.
     *
     * @param int $fileId what a failure names it by: its name is the person's, and stays out of the log
     */
    public function addFile(string $path, string $onDisk, int $size, int $fileId): void
    {
        $this->entry(['path' => $path, 'size' => $size, 'onDisk' => $onDisk, 'file' => $fileId]);
    }

    /**
     * @return \Generator<int, array{path: string, size: int, offset?: int, onDisk?: string, file?: int}>
     */
    public function entries(): \Generator
    {
        rewind($this->index);
        while (false !== $line = fgets($this->index)) {
            /** @var array{path: string, size: int, offset?: int, onDisk?: string, file?: int} $entry */
            $entry = json_decode($line, true, 8, \JSON_THROW_ON_ERROR);
            yield $entry;
        }
    }

    /**
     * @param array{path: string, size: int, offset?: int, onDisk?: string, file?: int} $entry
     *
     * @return resource
     *
     * @throws \RuntimeException when an uploaded file is not the one that was counted; it names the file by its id, never by its name
     */
    public function open(array $entry)
    {
        if (isset($entry['onDisk'])) {
            $stream = @fopen($entry['onDisk'], 'r');
            if (false === $stream) {
                throw new \RuntimeException(\sprintf('File %d of the export is gone', $entry['file'] ?? 0));
            }
            // The rest of a longer file would be left out without a word.
            if ($entry['size'] !== (fstat($stream)['size'] ?? null)) {
                throw new \RuntimeException(\sprintf('File %d of the export changed while it was sent', $entry['file'] ?? 0));
            }

            return $stream;
        }
        $stream = self::temporary();
        // Not as the offset of the copy: 0 means "from where the stream stands" there.
        fseek($this->texts, $entry['offset'] ?? 0);
        if ($entry['size'] > 0 && $entry['size'] !== stream_copy_to_stream($this->texts, $stream, $entry['size'])) {
            throw new \RuntimeException('A written part of the export could not be read back');
        }
        rewind($stream);

        return $stream;
    }

    /**
     * @param array<string, string|int> $entry
     */
    private function entry(array $entry): void
    {
        self::put($this->index, json_encode($entry, \JSON_THROW_ON_ERROR)."\n");
    }
}
