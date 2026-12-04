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
     * A project holds at most `MAX_SOURCES` files, counted in the database.
     */
    public function assertRoom(Project $project, int $adding): void
    {
        $have = $this->rows->countFilesInFolder($project->getUserId(), $project->getGroupKey());
        if ($have + $adding > $this->config->maxSources()) {
            throw ProjectException::limit('A project holds at most '.$this->config->maxSources().' sources');
        }
    }

    /**
     * Adds the row of a file just added to the project. The caller flushes.
     */
    public function record(Project $project, File $file, int $addedBy): ProjectFile
    {
        $existing = $this->rows->findInProject((int) $project->getId(), (int) $file->getId());
        if ($existing instanceof ProjectFile) {
            return $existing;
        }
        $row = new ProjectFile((int) $file->getId(), (int) $project->getId(), self::originOf($file), $addedBy, self::parentOf($file));
        $this->em->persist($row);

        return $row;
    }

    public static function originOf(File $file): string
    {
        return match ($file->getSource()) {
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
    public static function parentOf(File $file): ?int
    {
        $sourceId = $file->getSourceId();
        if (MailFileIntake::SOURCE !== $file->getSource() || null === $sourceId || 1 !== preg_match('/^\d{1,18}$/', $sourceId)) {
            return null;
        }

        return (int) $sourceId;
    }
}
