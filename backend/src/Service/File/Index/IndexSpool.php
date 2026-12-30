<?php

declare(strict_types=1);

namespace App\Service\File\Index;

use App\Service\File\FileHelper;
use App\Service\File\FileStorageService;

/**
 * Keeps the chunks still to be indexed next to the stored file, on the
 * storage every node sees, so the text of a large file goes neither through
 * the queue nor through the memory of a worker. Whatever deletes the stored
 * file deletes them too ({@see FileStorageService::deleteFile()}).
 *
 * The state is rewritten in place: closing the file publishes it to the
 * other nodes, and a run that was discarded cannot come back.
 */
final readonly class IndexSpool
{
    /** The storage is a network disk on a cluster: a few large writes, not one per chunk. */
    private const WRITE_BYTES = 1_048_576;

    public function __construct(private FileStorageService $storage)
    {
    }

    /**
     * @param \Iterator<int, array{content: string, start_line: int, end_line: int}> $chunks started, not rewound
     *
     * @throws \RuntimeException when the storage does not take it
     */
    public function create(string $filePath, IndexRun $run, \Iterator $chunks): void
    {
        [$state, $spool] = $this->paths($filePath);
        $run->next = $chunks->valid() ? $chunks->key() : 0;
        $handle = @fopen($spool, 'w') ?: throw new \RuntimeException('The rest of the file could not be put aside');
        try {
            $lines = '';
            for (; $chunks->valid(); $chunks->next()) {
                $chunk = $chunks->current();
                $lines .= json_encode([$chunk['content'], $chunk['start_line'], $chunk['end_line']], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)."\n";
                if (\strlen($lines) >= self::WRITE_BYTES) {
                    self::write($handle, $lines);
                    $lines = '';
                }
            }
            self::write($handle, $lines);
        } finally {
            fclose($handle);
        }
        FileHelper::setFilePermissions($spool);
        if (false === FileHelper::writeFile($state, json_encode($run, \JSON_THROW_ON_ERROR))) {
            throw new \RuntimeException('The rest of the file could not be put aside');
        }
    }

    /** @param resource $handle */
    private static function write($handle, string $lines): void
    {
        if (\strlen($lines) !== @fwrite($handle, $lines)) {
            throw new \RuntimeException('The rest of the file could not be put aside');
        }
    }

    public function load(string $filePath, int $fileId): ?IndexRun
    {
        if ('' === $filePath) {
            return null;
        }
        $json = @file_get_contents($this->paths($filePath)[0]);
        $run = \is_string($json) ? IndexRun::fromJson($json) : null;

        return $run?->fileId === $fileId ? $run : null;
    }

    /**
     * @return bool false when the run was discarded or replaced meanwhile
     *
     * @throws \RuntimeException when the storage does not take it; the run is still the current one
     */
    public function save(string $filePath, IndexRun $run): bool
    {
        $current = $this->load($filePath, $run->fileId);
        if (null !== $current && $current->token !== $run->token) {
            return false;
        }
        $path = $this->paths($filePath)[0];
        $handle = null === $current ? false : @fopen($path, 'r+');
        if (false === $handle) {
            clearstatcache(true, $path);

            return file_exists($path) ? throw new \RuntimeException('The state of the index run could not be read') : false;
        }
        $json = json_encode($run, \JSON_THROW_ON_ERROR);
        $written = @fwrite($handle, $json);
        ftruncate($handle, \strlen($json));
        if (!fclose($handle) || \strlen($json) !== $written) {
            throw new \RuntimeException('The state of the index run could not be saved');
        }

        return true;
    }

    public function chunks(string $filePath, IndexRun $run): SpooledChunks
    {
        $handle = @fopen($this->paths($filePath)[1], 'r') ?: throw new \RuntimeException('The rest of the file is gone');

        return new SpooledChunks($handle, $run->offset, $run->next);
    }

    public function discard(string $filePath): void
    {
        if ('' === $filePath) {
            return;
        }
        foreach ($this->paths($filePath) as $path) {
            @unlink($path);
        }
    }

    /**
     * @return array{0: string, 1: string} the state, the chunks
     */
    private function paths(string $filePath): array
    {
        return array_map($this->storage->getAbsolutePath(...), self::relativePaths($filePath));
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function relativePaths(string $filePath): array
    {
        return [$filePath.'.index.json', $filePath.'.index.jsonl'];
    }
}
