<?php

declare(strict_types=1);

namespace App\Service\Project\Status;

use App\Entity\Project;
use App\Service\Project\Sharing\ProjectLive;
use App\Service\Project\Sharing\ProjectPrivacy;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Stores the written status. Everybody in the project reads it, so a text
 * that was written from what one person had before the first invitation is
 * thrown away when somebody was invited while the model wrote it (§0 #99).
 */
final readonly class ProjectStatusStore
{
    public function __construct(
        private ProjectPrivacy $privacy,
        private ProjectLive $live,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /** Asked before the board is read for the text, and handed to {@see store()}. */
    public function isShared(Project $project): bool
    {
        return $this->privacy->isShared($project);
    }

    public function store(Project $project, ?string $text, bool $wasShared): void
    {
        $stored = $this->em->wrapInTransaction(function () use ($project, $text, $wasShared): ?Project {
            $project = $this->privacy->hold($project);
            if ($this->privacy->isShared($project) !== $wasShared || (null === $text && null === $project->getStatusText())) {
                return null;
            }
            $project->writeStatus($text, \DateTimeImmutable::createFromInterface($this->clock->now()));

            return $project;
        });
        if ($stored instanceof Project) {
            $this->live->statusWritten($stored);
        }
    }
}
