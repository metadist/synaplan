<?php

declare(strict_types=1);

namespace App\Entity;

use App\Model\SecretPlace;
use App\Repository\ProjectMemberFeedRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * The address one person's calendar app reads the dates of one project from.
 * The row holds no working address: a hash it is found by, and the token
 * encrypted with the key of the installation. Written by
 * {@see ProjectMemberFeedRepository::put()} only.
 */
#[ORM\Entity(repositoryClass: ProjectMemberFeedRepository::class)]
#[ORM\Table(name: 'BPROJECTMEMBERFEEDS')]
#[ORM\UniqueConstraint(name: 'uniq_project_member_feed', columns: ['BPROJECTID', 'BUSERID'])]
#[ORM\UniqueConstraint(name: 'uniq_project_member_feed_token', columns: ['BTOKEN'])]
#[ORM\Index(columns: ['BUSERID'], name: 'idx_project_member_feed_user')]
class ProjectMemberFeed
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private int $id;

    #[ORM\Column(name: 'BPROJECTID', type: 'bigint')]
    private int $projectId;

    #[ORM\Column(name: 'BUSERID', type: 'bigint')]
    private int $userId;

    /** SHA-256 of the token, base64url without padding. */
    #[ORM\Column(name: 'BTOKEN', type: 'string', length: 43, options: ['fixed' => true])]
    private string $tokenHash;

    /** length 65535 pins the DBAL comparator to TEXT, the migration DDL, instead of LONGTEXT. */
    #[ORM\Column(name: 'BTOKENSEALED', type: 'text', length: 65535, nullable: true)]
    private ?string $sealedToken = null;

    /** IANA zone of the screen the address was made at: a calendar app names none. */
    #[ORM\Column(name: 'BTIMEZONE', type: 'string', length: 64, nullable: true)]
    private ?string $timezone = null;

    #[ORM\Column(name: 'BCREATED', type: 'datetime_immutable')]
    private \DateTimeImmutable $created;

    /** When a calendar last read it, to the minute. */
    #[ORM\Column(name: 'BLASTREADAT', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastReadAt = null;

    public function __construct(int $projectId, int $userId, string $tokenHash, \DateTimeImmutable $created)
    {
        $this->projectId = $projectId;
        $this->userId = $userId;
        $this->tokenHash = $tokenHash;
        $this->created = $created;
    }

    /** What the sealed token is bound to when it is encrypted ({@see SecretPlace}). */
    public static function tokenPlace(int $userId): string
    {
        return SecretPlace::column('BPROJECTMEMBERFEEDS', 'BTOKENSEALED', $userId);
    }

    public function getId(): int
    {
        return (int) $this->id;
    }

    public function getProjectId(): int
    {
        return (int) $this->projectId;
    }

    public function getUserId(): int
    {
        return (int) $this->userId;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getSealedToken(): ?string
    {
        return $this->sealedToken;
    }

    public function getTimezone(): ?string
    {
        return $this->timezone;
    }

    public function getCreated(): \DateTimeImmutable
    {
        return $this->created;
    }

    public function getLastReadAt(): ?\DateTimeImmutable
    {
        return $this->lastReadAt;
    }
}
