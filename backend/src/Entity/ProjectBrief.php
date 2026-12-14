<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProjectBriefRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One version of the brief the AI keeps about a project: what it is for,
 * where it stands, what is open. The highest version of a project is the
 * one every chat of the project reads. No person reads or edits it.
 */
#[ORM\Entity(repositoryClass: ProjectBriefRepository::class)]
#[ORM\Table(name: 'BPROJECTBRIEFS')]
#[ORM\UniqueConstraint(name: 'uniq_project_brief_version', columns: ['BPROJECTID', 'BVERSION'])]
class ProjectBrief
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'BPROJECTID', type: 'bigint')]
    private int $projectId;

    #[ORM\Column(name: 'BVERSION', type: 'integer')]
    private int $version;

    #[ORM\Column(name: 'BTEXT', type: 'text', length: 4294967295)]
    private string $text;

    /** The chat whose answer led to this version; null for a reset. */
    #[ORM\Column(name: 'BCHATID', type: 'bigint', nullable: true)]
    private ?int $chatId;

    /** When the version was written, in Unix seconds. */
    #[ORM\Column(name: 'BAT', type: 'bigint')]
    private int $at;

    public function __construct(int $projectId, int $version, string $text, ?int $chatId, int $at)
    {
        $this->projectId = $projectId;
        $this->version = $version;
        $this->text = $text;
        $this->chatId = $chatId;
        $this->at = $at;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProjectId(): int
    {
        return $this->projectId;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getChatId(): ?int
    {
        return $this->chatId;
    }

    public function getAt(): int
    {
        return $this->at;
    }
}
