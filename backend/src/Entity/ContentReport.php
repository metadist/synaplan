<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ContentReportRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A report of objectionable content.
 *
 * The report targets a piece of content (a chat message or a file) by type + id.
 * Everything else is resolved server-side: the kind (an AI answer in the
 * reporter's own chat, or content someone else shared), the chat a message
 * belongs to, the owner (BREPORTEDUSERID, only for shared content) and a
 * snapshot of the content as evidence. A reporter without an account
 * (a visitor of a public share link) has BREPORTERID 0 and may leave an address.
 */
#[ORM\Entity(repositoryClass: ContentReportRepository::class)]
#[ORM\Table(name: 'BCONTENT_REPORTS')]
#[ORM\Index(columns: ['BSTATUS'], name: 'IDX_CONTENT_REPORT_STATUS')]
#[ORM\Index(columns: ['BREPORTERID'], name: 'IDX_CONTENT_REPORT_REPORTER')]
#[ORM\Index(columns: ['BREPORTEDUSERID'], name: 'IDX_CONTENT_REPORT_REPORTED_USER')]
#[ORM\Index(columns: ['BCHATID'], name: 'IDX_CONTENT_REPORT_CHAT')]
class ContentReport
{
    public const STATUS_OPEN = 'open';
    public const STATUS_REVIEWED = 'reviewed';
    public const STATUS_ACTIONED = 'actioned';
    public const STATUS_DISMISSED = 'dismissed';

    public const CONTENT_TYPE_MESSAGE = 'message';
    public const CONTENT_TYPE_FILE = 'file';
    /** A whole chat, reported from its public page without naming one message. */
    public const CONTENT_TYPE_CHAT = 'chat';

    /** Feedback on an AI answer in the reporter's own chat: nobody else is involved. */
    public const KIND_AI_OUTPUT = 'ai_output';
    /** Content another account shared with the reporter or published by link. */
    public const KIND_SHARED_CONTENT = 'shared_content';

    public const ACTION_CONTENT_REMOVED = 'content_removed';
    public const ACTION_CONTENT_RESTORED = 'content_restored';

    /** A visitor of a public share link who has no account. */
    public const ANONYMOUS_REPORTER = 0;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'BREPORTERID', type: 'bigint')]
    private int $reporterId = 0;

    #[ORM\Column(name: 'BKIND', length: 24, options: ['default' => 'shared_content'])]
    private string $kind = self::KIND_SHARED_CONTENT;

    #[ORM\Column(name: 'BREPORTEREMAIL', length: 255, nullable: true)]
    private ?string $reporterEmail = null;

    #[ORM\Column(name: 'BCONTENTTYPE', length: 24)]
    private string $contentType = self::CONTENT_TYPE_MESSAGE;

    #[ORM\Column(name: 'BCONTENTID', type: 'bigint')]
    private int $contentId = 0;

    #[ORM\Column(name: 'BCHATID', type: 'bigint', nullable: true)]
    private ?int $chatId = null;

    #[ORM\Column(name: 'BREPORTEDUSERID', type: 'bigint', nullable: true)]
    private ?int $reportedUserId = null;

    #[ORM\Column(name: 'BREASON', length: 48)]
    private string $reason = '';

    #[ORM\Column(name: 'BDETAILS', type: 'text', nullable: true)]
    private ?string $details = null;

    #[ORM\Column(name: 'BSNAPSHOT', type: 'text', nullable: true)]
    private ?string $snapshot = null;

    #[ORM\Column(name: 'BSTATUS', length: 24, options: ['default' => 'open'])]
    private string $status = self::STATUS_OPEN;

    #[ORM\Column(name: 'BACTION', length: 24, nullable: true)]
    private ?string $action = null;

    #[ORM\Column(name: 'BDECISIONNOTE', type: 'text', nullable: true)]
    private ?string $decisionNote = null;

    #[ORM\Column(name: 'BCREATED', length: 20)]
    private string $created = '';

    #[ORM\Column(name: 'BREVIEWEDBY', type: 'bigint', nullable: true)]
    private ?int $reviewedBy = null;

    #[ORM\Column(name: 'BREVIEWEDAT', length: 20, nullable: true)]
    private ?string $reviewedAt = null;

    #[ORM\Column(name: 'BNOTIFIEDAT', length: 20, nullable: true)]
    private ?string $notifiedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReporterId(): int
    {
        return $this->reporterId;
    }

    public function setReporterId(int $reporterId): self
    {
        $this->reporterId = $reporterId;

        return $this;
    }

    public function getContentType(): string
    {
        return $this->contentType;
    }

    public function setContentType(string $contentType): self
    {
        $this->contentType = $contentType;

        return $this;
    }

    public function getContentId(): int
    {
        return $this->contentId;
    }

    public function setContentId(int $contentId): self
    {
        $this->contentId = $contentId;

        return $this;
    }

    public function getReportedUserId(): ?int
    {
        return $this->reportedUserId;
    }

    public function setReportedUserId(?int $reportedUserId): self
    {
        $this->reportedUserId = $reportedUserId;

        return $this;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function setReason(string $reason): self
    {
        $this->reason = $reason;

        return $this;
    }

    public function getDetails(): ?string
    {
        return $this->details;
    }

    public function setDetails(?string $details): self
    {
        $this->details = $details;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function getCreated(): string
    {
        return $this->created;
    }

    public function setCreated(string $created): self
    {
        $this->created = $created;

        return $this;
    }

    public function getReviewedBy(): ?int
    {
        return $this->reviewedBy;
    }

    public function setReviewedBy(?int $reviewedBy): self
    {
        $this->reviewedBy = $reviewedBy;

        return $this;
    }

    public function getReviewedAt(): ?string
    {
        return $this->reviewedAt;
    }

    public function setReviewedAt(?string $reviewedAt): self
    {
        $this->reviewedAt = $reviewedAt;

        return $this;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function setKind(string $kind): self
    {
        $this->kind = $kind;

        return $this;
    }

    public function isSharedContent(): bool
    {
        return self::KIND_SHARED_CONTENT === $this->kind;
    }

    public function getReporterEmail(): ?string
    {
        return $this->reporterEmail;
    }

    public function setReporterEmail(?string $reporterEmail): self
    {
        $this->reporterEmail = $reporterEmail;

        return $this;
    }

    public function getChatId(): ?int
    {
        return $this->chatId;
    }

    public function setChatId(?int $chatId): self
    {
        $this->chatId = $chatId;

        return $this;
    }

    public function getSnapshot(): ?string
    {
        return $this->snapshot;
    }

    public function setSnapshot(?string $snapshot): self
    {
        $this->snapshot = $snapshot;

        return $this;
    }

    public function getAction(): ?string
    {
        return $this->action;
    }

    public function setAction(?string $action): self
    {
        $this->action = $action;

        return $this;
    }

    public function getDecisionNote(): ?string
    {
        return $this->decisionNote;
    }

    public function setDecisionNote(?string $decisionNote): self
    {
        $this->decisionNote = $decisionNote;

        return $this;
    }

    public function getNotifiedAt(): ?string
    {
        return $this->notifiedAt;
    }

    public function setNotifiedAt(?string $notifiedAt): self
    {
        $this->notifiedAt = $notifiedAt;

        return $this;
    }
}
