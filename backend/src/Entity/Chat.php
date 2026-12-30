<?php

namespace App\Entity;

use App\Repository\ChatRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ChatRepository::class)]
#[ORM\Table(name: 'BCHATS')]
#[ORM\Index(columns: ['BUSERID'], name: 'idx_chat_user')]
#[ORM\Index(columns: ['BSHARETOKEN'], name: 'idx_chat_share')]
#[ORM\Index(columns: ['BSOURCE'], name: 'idx_chat_source')]
#[ORM\Index(columns: ['BPROJECTID'], name: 'idx_chat_project')]
class Chat
{
    public const SOURCE_WEB = 'web';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'BUSERID', type: 'integer')]
    private int $userId;

    #[ORM\Column(name: 'BTITLE', type: 'string', length: 255, nullable: true)]
    private ?string $title = null;

    #[ORM\Column(name: 'BCREATEDAT', type: 'datetime')]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(name: 'BUPDATEDAT', type: 'datetime')]
    private \DateTimeInterface $updatedAt;

    #[ORM\Column(name: 'BSHARETOKEN', type: 'string', length: 64, nullable: true, unique: true)]
    private ?string $shareToken = null;

    #[ORM\Column(name: 'BISPUBLIC', type: 'boolean', options: ['default' => false])]
    private bool $isPublic = false;

    /** @var string Channel source: web, whatsapp, email, widget, telegram */
    #[ORM\Column(name: 'BSOURCE', type: 'string', length: 16, options: ['default' => 'web'])]
    private string $source = 'web';

    /**
     * Path to the OG image for social media sharing.
     * This is a relative path from the uploads directory (e.g., "og/12/abc123.jpg").
     * The image is generated when sharing is enabled and verified to exist before use.
     */
    #[ORM\Column(name: 'BOGIMAGEPATH', type: 'string', length: 255, nullable: true)]
    private ?string $ogImagePath = null;

    #[ORM\Column(name: 'BPINNED', type: 'boolean', options: ['default' => false])]
    private bool $pinned = false;

    #[ORM\Column(name: 'BPINNEDAT', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $pinnedAt = null;

    #[ORM\Column(name: 'BARCHIVED', type: 'boolean', options: ['default' => false])]
    private bool $archived = false;

    /** JSON list of lowercase tags, e.g. ["weekly","ops"]. */
    #[ORM\Column(name: 'BTAGS', type: 'string', length: 500, options: ['default' => '[]'])]
    private string $tags = '[]';

    /** The project this chat belongs to; its knowledge folder is pinned for every turn. */
    #[ORM\Column(name: 'BPROJECTID', type: 'bigint', nullable: true)]
    private ?int $projectId = null;

    #[ORM\Column(name: 'BPROJECTSHARED', type: 'boolean', options: ['default' => false])]
    private bool $projectShared = false;

    /** `project` or `project_personal`; null outside a project. */
    #[ORM\Column(name: 'BMEMORYMODE', type: 'string', length: 20, nullable: true)]
    private ?string $memoryMode = null;

    #[ORM\OneToMany(mappedBy: 'chat', targetEntity: Message::class)]
    private Collection $messages;

    public function __construct()
    {
        $this->messages = new ArrayCollection();
        $this->createdAt = new \DateTime();
        $this->updatedAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProjectId(): ?int
    {
        return null === $this->projectId ? null : (int) $this->projectId;
    }

    public function setProjectId(?int $projectId): self
    {
        if ($projectId !== $this->getProjectId()) {
            // Shared with the people of one project is not shared with those of the next.
            $this->projectShared = false;
        }
        $this->projectId = $projectId;
        if (null === $projectId) {
            $this->memoryMode = null;
        }

        return $this;
    }

    public function isProjectShared(): bool
    {
        return $this->projectShared;
    }

    /** Shows the chat to everybody in its project, or to its person alone again. */
    public function shareWithProject(bool $shared): self
    {
        $this->projectShared = $shared && null !== $this->projectId;

        return $this;
    }

    public function getMemoryMode(): ?string
    {
        return $this->memoryMode;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function setUserId(int $userId): self
    {
        $this->userId = $userId;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeInterface $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): \DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeInterface $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getShareToken(): ?string
    {
        return $this->shareToken;
    }

    public function setShareToken(?string $shareToken): self
    {
        $this->shareToken = $shareToken;

        return $this;
    }

    /**
     * Generate a short, URL-friendly share token.
     * Uses 12 random bytes = 24 hex characters (2^96 possibilities).
     * Old tokens (64 chars) remain valid for backwards compatibility.
     */
    public function generateShareToken(): self
    {
        $this->shareToken = bin2hex(random_bytes(12));

        return $this;
    }

    public function isPublic(): bool
    {
        return $this->isPublic;
    }

    public function setIsPublic(bool $isPublic): self
    {
        $this->isPublic = $isPublic;

        return $this;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function setSource(string $source): self
    {
        $this->source = $source;

        return $this;
    }

    public function getOgImagePath(): ?string
    {
        return $this->ogImagePath;
    }

    public function setOgImagePath(?string $ogImagePath): self
    {
        $this->ogImagePath = $ogImagePath;

        return $this;
    }

    public function isPinned(): bool
    {
        return $this->pinned;
    }

    public function setPinned(bool $pinned): self
    {
        $this->pinned = $pinned;

        return $this;
    }

    public function getPinnedAt(): ?\DateTimeInterface
    {
        return $this->pinnedAt;
    }

    public function setPinnedAt(?\DateTimeInterface $pinnedAt): self
    {
        $this->pinnedAt = $pinnedAt;

        return $this;
    }

    /**
     * Pins or unpins the chat. Pinning is list placement, not activity: the
     * last activity stays, so an unpinned chat returns to where it was in
     * the history, and a chat pinned again keeps its first pin time.
     */
    public function pin(bool $pinned): self
    {
        if ($pinned !== $this->pinned) {
            $this->pinned = $pinned;
            $this->pinnedAt = $pinned ? new \DateTime() : null;
        }

        return $this;
    }

    public function getMessages(): Collection
    {
        return $this->messages;
    }

    public function addMessage(Message $message): self
    {
        if (!$this->messages->contains($message)) {
            $this->messages->add($message);
            $message->setChat($this);
        }

        return $this;
    }

    public function removeMessage(Message $message): self
    {
        if ($this->messages->removeElement($message)) {
            if ($message->getChat() === $this) {
                $message->setChat(null);
            }
        }

        return $this;
    }

    public function updateTimestamp(): self
    {
        $this->updatedAt = new \DateTime();

        return $this;
    }

    public function isArchived(): bool
    {
        return $this->archived;
    }

    public function setArchived(bool $archived): self
    {
        $this->archived = $archived;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getTags(): array
    {
        $decoded = json_decode($this->tags, true);
        if (!is_array($decoded)) {
            return [];
        }
        $tags = [];
        foreach ($decoded as $tag) {
            if (is_string($tag) && '' !== $tag) {
                $tags[] = $tag;
            }
        }

        return $tags;
    }

    /**
     * @param list<string> $tags
     */
    public function setTags(array $tags): self
    {
        $clean = [];
        foreach ($tags as $tag) {
            $normalized = strtolower(trim($tag));
            $normalized = preg_replace('/[^a-z0-9_-]+/', '', $normalized) ?? '';
            if ('' === $normalized || strlen($normalized) > 32 || isset($clean[$normalized])) {
                continue;
            }
            $clean[$normalized] = $normalized;
            if (count($clean) >= 8) {
                break;
            }
        }
        $this->tags = json_encode(array_values($clean), \JSON_THROW_ON_ERROR);

        return $this;
    }
}
