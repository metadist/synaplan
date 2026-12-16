<?php

declare(strict_types=1);

namespace App\Service\Project;

/**
 * Where a link source of a project points and when it was last read. Both
 * are null for a file or a text.
 */
final readonly class ProjectSourceLink
{
    public function __construct(
        public ?string $url = null,
        public ?int $fetchedAt = null,
    ) {
    }

    /**
     * @return array{sourceUrl: ?string, fetchedAt: ?int}
     */
    public function toArray(): array
    {
        return ['sourceUrl' => $this->url, 'fetchedAt' => $this->fetchedAt];
    }
}
