<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

/** One list of `project.json`, written entry by entry. */
final class ProjectExportList
{
    /** @var resource */
    private $stream;

    private bool $empty = true;

    public function __construct()
    {
        $this->stream = ProjectExportSpool::temporary();
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function add(array $entry): void
    {
        ProjectExportSpool::put($this->stream, ($this->empty ? "\n" : ",\n").'    '.self::json($entry));
        $this->empty = false;
    }

    /**
     * @param resource $target
     */
    public function writeTo($target): void
    {
        ProjectExportSpool::put($target, '[');
        rewind($this->stream);
        if (stream_copy_to_stream($this->stream, $target) !== ftell($this->stream)) {
            throw new \RuntimeException('Could not keep a part of the export');
        }
        ProjectExportSpool::put($target, $this->empty ? ']' : "\n  ]");
        fclose($this->stream);
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
