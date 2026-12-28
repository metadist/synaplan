<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Repository\ProjectFileRepository;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\ProjectSourceService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The `BPROJECTFILES` row of a project file. A source added through the
 * project gets its row at once. A file that reached the project's folder
 * another way (an attachment a mail unpacked later) has none until a person
 * moves it; until then the list derives its origin from the file itself.
 */
final readonly class ProjectFileRows
{
    public function __construct(
        private ProjectFileRepository $rows,
        private EntityManagerInterface $em,
        private ProjectsConfig $config,
    ) {
    }

    /**
     * Refuses files beyond the limit an operator set (`PROJECTS.MAX_SOURCES`).
     *
     * @throws ProjectException 409
     */
    public function assertRoom(Project $project, int $adding): void
    {
        if (!$this->hasRoom($project, $adding)) {
            throw ProjectException::limit('A project holds at most '.$this->config->maxSources().' sources', ProjectException::PROJECT_FULL);
        }
    }

    /** Whether the project takes this many more files. Without a limit it always does, and nothing is counted (§0 #219). */
    public function hasRoom(Project $project, int $adding): bool
    {
        $max = $this->config->maxSources();

        return null === $max || $this->rows->countFilesInFolder($project->getUserId(), $project->getGroupKey()) + $adding <= $max;
    }

    public function has(Project $project, File $file): bool
    {
        return null !== $this->rows->findInProject((int) $project->getId(), (int) $file->getId());
    }

    /**
     * Adds the row of a file just added to the project. The caller flushes.
     *
     * @param string|null $origin where the file came from when the file itself
     *                            does not say (a chat attachment, a made file)
     */
    public function record(Project $project, File $file, int $addedBy, ?string $origin = null): ProjectFile
    {
        $existing = $this->rows->findInProject((int) $project->getId(), (int) $file->getId());
        if ($existing instanceof ProjectFile) {
            return $existing;
        }
        $row = new ProjectFile((int) $file->getId(), (int) $project->getId(), $origin ?? self::originOf($file->getSource()), $addedBy, self::parentOf($file->getSource(), $file->getSourceId()));
        $this->em->persist($row);

        return $row;
    }

    /** @param string $source `BFILES.BSOURCE` */
    public static function originOf(string $source): string
    {
        return match ($source) {
            ProjectSourceService::SOURCE_LINK => ProjectFile::ORIGIN_LINK,
            ProjectSourceService::SOURCE_TEXT => ProjectFile::ORIGIN_TEXT,
            MailFileIntake::SOURCE => ProjectFile::ORIGIN_MAIL,
            default => ProjectFile::ORIGIN_UPLOAD,
        };
    }

    /**
     * The mail an attachment came from. The ID is only ever used inside the
     * same project's list, never to load a file on its own.
     */
    public static function parentOf(string $source, ?string $sourceId): ?int
    {
        if (MailFileIntake::SOURCE !== $source || null === $sourceId || 1 !== preg_match('/^\d{1,18}$/', $sourceId)) {
            return null;
        }

        return (int) $sourceId;
    }
}
