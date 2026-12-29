<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\ProjectFile;

/**
 * Where a source of a project is shown and where it came from (`03` §20.5):
 * its group, the one line of what was read, its origin, for an attachment
 * its mail, for a mail its head and the number of its attachments.
 */
final readonly class ProjectSourcePlace
{
    /**
     * @param array{from: ?string, date: ?string, subject: ?string}|null $mail
     */
    public function __construct(
        public ?string $group = null,
        public ?string $summary = null,
        public string $origin = 'upload',
        public ?int $parentId = null,
        public int $attachments = 0,
        public ?array $mail = null,
        public ?string $takenAt = null,
        public ?string $thumbUrl = null,
        public bool $sorting = false,
        public ?string $calendar = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'group' => $this->group,
            'summary' => $this->summary,
            'origin' => $this->origin,
            'parentId' => $this->parentId,
            'attachments' => $this->attachments,
            'mail' => $this->mail,
            'takenAt' => $this->takenAt,
            'thumbUrl' => $this->thumbUrl,
            'sorting' => $this->sorting,
            // An app from before `older` refuses a value it does not know, and with it the whole list of files.
            'calendar' => ProjectFile::CALENDAR_OLDER === $this->calendar ? ProjectFile::CALENDAR_NOTHING_NEW : $this->calendar,
            'calendarOlder' => ProjectFile::CALENDAR_OLDER === $this->calendar,
        ];
    }
}
