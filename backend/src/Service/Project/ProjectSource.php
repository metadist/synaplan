<?php

declare(strict_types=1);

namespace App\Service\Project;

/**
 * One source of a project as the API shows it, with where it is shown
 * (`group`), where it came from (`origin`) and, for a mail, its head and the
 * number of its attachments in the project (`03` §20.5).
 */
final readonly class ProjectSource
{
    public const KIND_FILE = 'file';
    public const KIND_LINK = 'link';
    public const KIND_TEXT = 'text';

    public const STATE_READING = 'reading';
    public const STATE_READY = 'ready';
    public const STATE_FAILED = 'failed';
    /** A picture, film or recording that is stored but not read yet. */
    public const STATE_UNREAD = 'unread';

    public function __construct(
        public int $id,
        public string $name,
        public string $kind,
        public string $state,
        public ?string $reason,
        public ?string $sourceUrl,
        public ?int $fetchedAt,
        public int $size,
        public int $createdAt,
        public ProjectSourcePlace $place = new ProjectSourcePlace(),
        /** Why a failed file could not be read, as a `files.failure.*` code. */
        public ?string $failure = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'state' => $this->state,
            'reason' => $this->reason,
            'failure' => $this->failure,
            'sourceUrl' => $this->sourceUrl,
            'fetchedAt' => $this->fetchedAt,
            'size' => $this->size,
            'createdAt' => $this->createdAt,
            ...$this->place->toArray(),
        ];
    }
}
