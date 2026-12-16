<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ModerationBlockRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Content an operator removed from sharing after a report.
 *
 * While the row exists, the chat cannot be made public or shared with other
 * accounts again, and the file cannot get a public link. Lifting the block
 * deletes the row; it does not share anything again by itself.
 */
#[ORM\Entity(repositoryClass: ModerationBlockRepository::class)]
#[ORM\Table(name: 'BMODERATION_BLOCKS')]
#[ORM\UniqueConstraint(name: 'UNIQ_MODERATION_BLOCK_CONTENT', columns: ['BCONTENTTYPE', 'BCONTENTID'])]
class ModerationBlock
{
    public const CONTENT_TYPE_CHAT = 'chat';
    public const CONTENT_TYPE_FILE = 'file';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'BCONTENTTYPE', length: 24)]
    private string $contentType;

    #[ORM\Column(name: 'BCONTENTID', type: 'bigint')]
    private int $contentId;

    #[ORM\Column(name: 'BOWNERID', type: 'bigint')]
    private int $ownerId;

    #[ORM\Column(name: 'BREPORTID', type: 'bigint', nullable: true)]
    private ?int $reportId;

    #[ORM\Column(name: 'BBLOCKEDBY', type: 'bigint')]
    private int $blockedBy;

    #[ORM\Column(name: 'BCREATED', length: 20)]
    private string $created;

    public function __construct(string $contentType, int $contentId, int $ownerId, ?int $reportId, int $blockedBy, string $created)
    {
        $this->contentType = $contentType;
        $this->contentId = $contentId;
        $this->ownerId = $ownerId;
        $this->reportId = $reportId;
        $this->blockedBy = $blockedBy;
        $this->created = $created;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getContentType(): string
    {
        return $this->contentType;
    }

    public function getContentId(): int
    {
        return $this->contentId;
    }

    public function getOwnerId(): int
    {
        return $this->ownerId;
    }

    public function getReportId(): ?int
    {
        return $this->reportId;
    }

    public function getBlockedBy(): int
    {
        return $this->blockedBy;
    }

    public function getCreated(): string
    {
        return $this->created;
    }
}
