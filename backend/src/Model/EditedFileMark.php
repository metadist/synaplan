<?php

declare(strict_types=1);

namespace App\Model;

/** What is still to be done for a file that was saved from the office editor. */
final readonly class EditedFileMark
{
    /**
     * @param string $revision     which save this is about; every save has another one
     * @param bool   $isSearchable whether the search index had the file, and gets it again
     * @param bool   $isAwaited    whether a message is on its way that looks after the file when nobody closes it
     */
    public function __construct(
        public string $revision,
        public bool $isSearchable,
        public bool $isAwaited,
    ) {
    }

    /** The same for the version that is stored now. */
    public function renewed(): self
    {
        return new self(self::newRevision(), $this->isSearchable, $this->isAwaited);
    }

    public static function newRevision(): string
    {
        return bin2hex(random_bytes(8));
    }

    public static function fromJson(string $json): ?self
    {
        $data = json_decode($json, true);
        if (!\is_array($data) || !\is_string($data['revision'] ?? null)) {
            return null;
        }

        return new self($data['revision'], true === ($data['searchable'] ?? null), true === ($data['awaited'] ?? null));
    }

    public function toJson(): string
    {
        return json_encode(['revision' => $this->revision, 'searchable' => $this->isSearchable, 'awaited' => $this->isAwaited], \JSON_THROW_ON_ERROR);
    }
}
