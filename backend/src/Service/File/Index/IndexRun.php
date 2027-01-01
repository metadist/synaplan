<?php

declare(strict_types=1);

namespace App\Service\File\Index;

/**
 * The rest of one file a worker indexes in short steps: where it stands and
 * what to do at the end. {@see IndexSpool} keeps it next to the chunks.
 */
final class IndexRun implements \JsonSerializable
{
    /** Steps handed over; a message for an earlier one is a duplicate. */
    public int $step = 0;
    /** Where the next chunk starts in the spool, and its position in the file. */
    public int $offset = 0;
    public int $next = 0;
    public int $stored = 0;
    public int $failed = 0;
    /** Attempts, and calls by the reaper, since the last stored window. */
    public int $attempts = 0;
    public int $nudges = 0;
    /** Looks at a vector store that was away, since the last stored window. */
    public int $waits = 0;
    /** The vector store that has the entries stored so far. */
    public string $store = '';
    /** The version of a cloud file the text is of. */
    public ?string $version = null;
    /** {@see IndexCompletion::stampOf()} the file whose text it is. */
    public ?string $stamp = null;

    public function __construct(
        public readonly string $token,
        public readonly int $fileId,
        public readonly int $userId,
        public readonly int $fileType,
        public readonly int $modelId,
        /** The folder of the index entries, and the one the file's row names. They differ for a file without a folder. */
        public string $groupKey,
        public ?string $rowGroup,
        public readonly bool $retainSource = true,
        public readonly ?string $usageSource = null,
        public readonly ?int $readerId = null,
    ) {
    }

    public function advance(int $offset, int $next, int $stored, int $failed): void
    {
        $this->offset = $offset;
        $this->next = $next;
        $this->stored += $stored;
        $this->failed += $failed;
        $this->attempts = 0;
        $this->nudges = 0;
        $this->waits = 0;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }

    /** Null for anything that is not a complete run. */
    public static function fromJson(string $json): ?self
    {
        try {
            $data = json_decode($json, true, 4, \JSON_THROW_ON_ERROR);
            if (!\is_array($data)) {
                return null;
            }
            $run = new self(
                $data['token'],
                $data['fileId'],
                $data['userId'],
                $data['fileType'],
                $data['modelId'],
                $data['groupKey'],
                $data['rowGroup'],
                $data['retainSource'],
                $data['usageSource'],
                $data['readerId'],
            );
            foreach (['step', 'offset', 'next', 'stored', 'failed', 'attempts', 'nudges', 'waits', 'store'] as $field) {
                $run->{$field} = $data[$field];
            }
            // A run put aside before these were kept has none.
            $run->version = $data['version'] ?? null;
            $run->stamp = $data['stamp'] ?? null;

            return $run;
        } catch (\JsonException|\TypeError|\ErrorException) {
            return null;
        }
    }
}
