<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

/** A person's calendar subscription address of a project, as the dialog shows it. */
final readonly class ProjectFeedAddress
{
    /**
     * @param string|null $url null when it was sealed with another key: it still works, but only a new one can be shown
     */
    public function __construct(
        #[\SensitiveParameter]
        public ?string $url,
        public \DateTimeImmutable $created,
        public ?\DateTimeImmutable $lastReadAt,
    ) {
    }

    /**
     * @return array{url: string|null, createdAt: string, lastReadAt: string|null}
     */
    public function toArray(): array
    {
        return [
            'url' => $this->url,
            'createdAt' => $this->created->format(\DateTimeInterface::ATOM),
            'lastReadAt' => $this->lastReadAt?->format(\DateTimeInterface::ATOM),
        ];
    }
}
