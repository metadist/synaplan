<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProjectFileRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A file of a project, beside its `BFILES` row (`03` §20.1). It says which
 * group the file is shown under and who set that group: a group a person set
 * (`person`) is never changed by the sorter.
 */
#[ORM\Entity(repositoryClass: ProjectFileRepository::class)]
#[ORM\Table(name: 'BPROJECTFILES')]
#[ORM\Index(columns: ['BPROJECTID'], name: 'idx_project_file_project')]
#[ORM\Index(columns: ['BPROJECTID', 'BGROUP'], name: 'idx_project_file_group')]
#[ORM\Index(columns: ['BPARENTFILEID'], name: 'idx_project_file_parent')]
#[ORM\Index(columns: ['BCHATID'], name: 'idx_project_file_chat')]
class ProjectFile
{
    public const BY_AI = 'ai';
    public const BY_PERSON = 'person';

    public const ORIGIN_UPLOAD = 'upload';
    public const ORIGIN_LINK = 'link';
    public const ORIGIN_TEXT = 'text';
    public const ORIGIN_CHAT = 'chat';
    public const ORIGIN_MADE = 'made';
    public const ORIGIN_MAIL = 'mail';

    public const VISIBILITY_PROJECT = 'project';
    /** Only who added it sees it. */
    public const VISIBILITY_PRIVATE = 'private';

    /** What came of a calendar file that was read; a refused one carries why. */
    public const CALENDAR_READ = 'read';
    public const CALENDAR_NOTHING_NEW = 'nothing';
    /** It says something else than a date of the project, in an older version than the date holds. */
    public const CALENDAR_OLDER = 'older';
    public const CALENDAR_FULL = 'full';

    public const META_READ_QUEUED = 'readQueuedAt';
    public const META_BOARD_READ = 'boardRead';
    private const META_READ_FOR = 'readFor';
    private const META_BOARD_PARTS = 'boardParts';
    private const META_BOARD_QUEUED = 'boardQueued';
    private const META_CALENDAR = 'calendar';

    #[ORM\Id]
    #[ORM\Column(name: 'BFILEID', type: 'bigint')]
    private int $fileId;

    #[ORM\Column(name: 'BPROJECTID', type: 'bigint')]
    private int $projectId;

    #[ORM\Column(name: 'BGROUP', type: 'string', length: 64, nullable: true)]
    private ?string $group = null;

    #[ORM\Column(name: 'BGROUPBY', type: 'string', length: 8, options: ['default' => 'ai'])]
    private string $groupBy = self::BY_AI;

    #[ORM\Column(name: 'BSUMMARY', type: 'string', length: 300, nullable: true)]
    private ?string $summary = null;

    #[ORM\Column(name: 'BORIGIN', type: 'string', length: 8)]
    private string $origin;

    #[ORM\Column(name: 'BPARENTFILEID', type: 'bigint', nullable: true)]
    private ?int $parentFileId;

    #[ORM\Column(name: 'BCHATID', type: 'bigint', nullable: true)]
    private ?int $chatId = null;

    #[ORM\Column(name: 'BTAKENAT', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $takenAt = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(name: 'BMETA', type: 'json', nullable: true)]
    private ?array $meta = null;

    #[ORM\Column(name: 'BVISIBILITY', type: 'string', length: 8, options: ['default' => 'project'])]
    private string $visibility = self::VISIBILITY_PROJECT;

    #[ORM\Column(name: 'BADDEDBY', type: 'bigint')]
    private int $addedBy;

    #[ORM\Column(name: 'BCREATED', type: 'datetime_immutable')]
    private \DateTimeImmutable $created;

    public function __construct(int $fileId, int $projectId, string $origin, int $addedBy, ?int $parentFileId = null)
    {
        $this->fileId = $fileId;
        $this->projectId = $projectId;
        $this->origin = $origin;
        $this->addedBy = $addedBy;
        $this->parentFileId = $parentFileId;
        $this->created = new \DateTimeImmutable();
    }

    public function getFileId(): int
    {
        return $this->fileId;
    }

    public function getProjectId(): int
    {
        return $this->projectId;
    }

    public function getGroup(): ?string
    {
        return $this->group;
    }

    public function getGroupBy(): string
    {
        return $this->groupBy;
    }

    /**
     * A person put the file into this group (or took it out of every group):
     * from now on the sorter leaves the row alone.
     */
    public function placeByPerson(?string $group): self
    {
        $this->group = $group;
        $this->groupBy = self::BY_PERSON;

        return $this;
    }

    /**
     * The sorter's group and "Read:" line. A row a person placed is never
     * changed by the sorter (`03` §20.4).
     */
    public function sortByAi(?string $group, ?string $summary): self
    {
        if (self::BY_AI === $this->groupBy) {
            $this->group = $group;
            $this->summary = $summary;
        }

        return $this;
    }

    public function getSummary(): ?string
    {
        return $this->summary;
    }

    public function setTakenAt(?\DateTimeImmutable $takenAt): self
    {
        $this->takenAt = $takenAt;

        return $this;
    }

    /**
     * When the file was handed to the background reader, or null. Kept in
     * `BMETA` so the file's own status stays what every other path expects.
     */
    public function getReadQueuedAt(): ?int
    {
        $at = $this->meta[self::META_READ_QUEUED] ?? null;

        return \is_int($at) ? $at : null;
    }

    /** @param int|null $payerId who asked for the reading and pays for it, when it is not who added the file */
    public function setReadQueuedAt(?int $at, ?int $payerId = null): self
    {
        if (null === $at || null !== $payerId) {
            $this->mark(self::META_READ_FOR, null === $at || $payerId === $this->addedBy ? null : $payerId);
        }

        return $this->mark(self::META_READ_QUEUED, $at);
    }

    /** Who pays for the reading the file waits for. */
    public function getReadFor(): int
    {
        $payer = $this->meta[self::META_READ_FOR] ?? null;

        return \is_int($payer) ? $payer : $this->addedBy;
    }

    /** The hash of the text the project's board has read from this file, or null while it has not. */
    public function getBoardRead(): ?string
    {
        $hash = $this->meta[self::META_BOARD_READ] ?? null;

        return \is_string($hash) ? $hash : null;
    }

    public function finishBoardRead(string $hash): self
    {
        return $this->mark(self::META_BOARD_PARTS, null)->mark(self::META_BOARD_QUEUED, null)->mark(self::META_BOARD_READ, $hash);
    }

    /** How many of a long file's parts the board has read, when it is split into this many. */
    public function getBoardParts(int $of): int
    {
        $parts = $this->meta[self::META_BOARD_PARTS] ?? null;

        return \is_array($parts) && ($parts[1] ?? null) === $of && \is_int($parts[0] ?? null) ? $parts[0] : 0;
    }

    public function setBoardParts(int $read, int $of): self
    {
        return $this->mark(self::META_BOARD_PARTS, [$read, $of]);
    }

    /** When the file was last queued to be read for the board, or null while nothing is under way. */
    public function getBoardQueuedAt(): ?int
    {
        $queued = $this->meta[self::META_BOARD_QUEUED] ?? null;

        return \is_array($queued) && \is_int($queued[0] ?? null) ? $queued[0] : null;
    }

    /** What the reading for the board waits for, or null when its turn simply has not come. */
    public function getBoardWaitsFor(): ?string
    {
        $queued = $this->meta[self::META_BOARD_QUEUED] ?? null;

        return \is_array($queued) && \is_string($queued[1] ?? null) ? $queued[1] : null;
    }

    public function setBoardQueued(?int $at, ?string $waitsFor = null): self
    {
        return $this->mark(self::META_BOARD_QUEUED, null === $at ? null : [$at, $waitsFor]);
    }

    /** What came of reading it as a calendar file, one of the constants or why it was refused; null for any other file and before it was read. */
    public function getCalendarOutcome(): ?string
    {
        $outcome = $this->meta[self::META_CALENDAR] ?? null;

        return \is_string($outcome) ? $outcome : null;
    }

    public function setCalendarOutcome(string $outcome): self
    {
        return $this->mark(self::META_CALENDAR, $outcome);
    }

    private function mark(string $key, mixed $value): self
    {
        $meta = $this->meta ?? [];
        if (null === $value) {
            unset($meta[$key]);
        } else {
            $meta[$key] = $value;
        }
        $this->meta = [] === $meta ? null : $meta;

        return $this;
    }

    public function getOrigin(): string
    {
        return $this->origin;
    }

    public function getParentFileId(): ?int
    {
        return $this->parentFileId;
    }

    public function getChatId(): ?int
    {
        return $this->chatId;
    }

    public function getTakenAt(): ?\DateTimeImmutable
    {
        return $this->takenAt;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getMeta(): ?array
    {
        return $this->meta;
    }

    public function isSeenBy(int $userId): bool
    {
        return self::VISIBILITY_PROJECT === $this->visibility || $this->addedBy === $userId;
    }

    /** Shows the file to everybody in the project, or to the person who added it alone. */
    public function showTo(string $visibility): self
    {
        $this->visibility = $visibility;

        return $this;
    }

    /** The chat of the project the file came through; null for one that was added to the project itself. */
    public function cameThroughChat(?int $chatId): self
    {
        $this->chatId = $chatId;

        return $this;
    }

    public function getVisibility(): string
    {
        return $this->visibility;
    }

    public function getAddedBy(): int
    {
        return $this->addedBy;
    }

    public function getCreated(): \DateTimeImmutable
    {
        return $this->created;
    }
}
