<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProjectBoardOpensRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * How often the board of a project was opened on one day (UTC). A plain
 * count: not who opened it, and nothing of what the board holds.
 */
#[ORM\Entity(repositoryClass: ProjectBoardOpensRepository::class)]
#[ORM\Table(name: 'BPROJECTBOARDOPENS')]
#[ORM\Index(columns: ['BDAY'], name: 'idx_project_board_opens_day')]
class ProjectBoardOpens
{
    #[ORM\Id]
    #[ORM\Column(name: 'BPROJECTID', type: 'bigint')]
    private int $projectId;

    #[ORM\Id]
    #[ORM\Column(name: 'BDAY', type: 'date_immutable')]
    private \DateTimeImmutable $day;

    #[ORM\Column(name: 'BCOUNT', type: 'integer')]
    private int $count;

    public function __construct(int $projectId, \DateTimeImmutable $day, int $count)
    {
        $this->projectId = $projectId;
        $this->day = $day;
        $this->count = $count;
    }

    public function getProjectId(): int
    {
        return (int) $this->projectId;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getCount(): int
    {
        return $this->count;
    }
}
