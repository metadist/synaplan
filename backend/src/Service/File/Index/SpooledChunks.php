<?php

declare(strict_types=1);

namespace App\Service\File\Index;

/**
 * The chunks of a spool from a given place on, one line in memory at a time.
 * {@see offset()} is where the current chunk starts, so a run that stops
 * before it goes on exactly there.
 *
 * @implements \Iterator<int, array{content: string, start_line: int, end_line: int}>
 */
final class SpooledChunks implements \Iterator
{
    /** @var array{content: string, start_line: int, end_line: int}|null */
    private ?array $chunk = null;

    /**
     * @param resource $handle
     */
    public function __construct(
        private $handle,
        private int $offset,
        private int $key,
    ) {
        fseek($this->handle, $this->offset);
        $this->read();
    }

    public function __destruct()
    {
        fclose($this->handle);
    }

    public function offset(): int
    {
        return $this->offset;
    }

    /** @return array{content: string, start_line: int, end_line: int} */
    public function current(): array
    {
        return $this->chunk ?? throw new \OutOfBoundsException('No chunk left in the spool');
    }

    public function key(): int
    {
        return $this->key;
    }

    public function next(): void
    {
        $this->offset = (int) ftell($this->handle);
        ++$this->key;
        $this->read();
    }

    public function valid(): bool
    {
        return null !== $this->chunk;
    }

    /** It is read once, from where it was opened. */
    public function rewind(): void
    {
    }

    private function read(): void
    {
        $line = fgets($this->handle);
        if (false === $line) {
            $this->chunk = null;

            return;
        }
        [$content, $start, $end] = json_decode($line, true, 3, \JSON_THROW_ON_ERROR);
        $this->chunk = ['content' => $content, 'start_line' => $start, 'end_line' => $end];
    }
}
