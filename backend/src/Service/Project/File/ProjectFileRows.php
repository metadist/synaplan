<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectVisibilityRepository;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\ProjectSourceService;
use App\Service\Project\Sharing\ProjectFileRelease;
use App\Service\Project\Sharing\ProjectPrivacy;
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
        private ProjectPrivacy $privacy,
        private ProjectVisibilityRepository $visibility,
        private ProjectFolderFiles $folder,
        private ProjectFileRelease $release,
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

        return null === $max || $this->rows->countFilesInFolder($this->privacy->accounts($project), $project->getGroupKey()) + $adding <= $max;
    }

    public function has(Project $project, File $file): bool
    {
        return null !== $this->rows->findInProject((int) $project->getId(), (int) $file->getId());
    }

    /**
     * Adds the row of a file just added to the project, and says who sees it
     * there. It is written while the project is held, so a first invitation
     * either finds the row or is over before it is written. So does the end
     * of a membership: a file whose person left while it was stored stays in
     * their library.
     *
     * @param int         $addedBy in whose account the file lies
     * @param string|null $origin  where the file came from when the file itself
     *                             does not say (a chat attachment, a made file)
     * @param int|null    $chatId  the chat it came through
     *
     * @throws ProjectException 404 when the file is not in the project any more
     */
    public function record(Project $project, File $file, int $addedBy, ?string $origin = null, ?int $chatId = null): ProjectFile
    {
        $existing = $this->rows->findInProject((int) $project->getId(), (int) $file->getId());
        if ($existing instanceof ProjectFile) {
            return $existing;
        }
        $row = new ProjectFile((int) $file->getId(), (int) $project->getId(), $origin ?? self::originOf($file->getSource()), $addedBy, self::parentOf($file->getSource(), $file->getSourceId()));
        $row->cameThroughChat($chatId);
        // What the caller changed is written first: holding the project reads it anew.
        $this->em->flush();
        $isIn = $this->em->wrapInTransaction(function () use ($project, $file, $row): bool {
            $held = $this->privacy->hold($project);
            if (!$this->folder->holdsNow($held, $file)) {
                return false;
            }
            if ($this->privacy->isShared($held)) {
                $row->showTo($this->visibilityOf($held, $file, $row));
            }
            $this->em->persist($row);

            return true;
        });
        if (!$isIn) {
            $this->release->late($project, $file);

            throw ProjectException::notFound('Project');
        }

        return $row;
    }

    /**
     * A file that is already in the project was attached in this chat too.
     * When everybody in the project reads the chat, they see the file.
     */
    public function attachedAgain(Project $project, File $file, Chat $chat): void
    {
        $this->em->wrapInTransaction(function () use ($project, $file, $chat): void {
            $held = $this->privacy->hold($project);
            if ($this->privacy->isShared($held) && !$this->privacy->ofChat($held, $chat->getId(), $chat->getUserId())->isPrivate()) {
                $this->visibility->showFile((int) $held->getId(), (int) $file->getId(), $file->getUserId());
            }
        });
    }

    /** A file that says nothing about where it came from is private when only a private chat has it. */
    private function visibilityOf(Project $project, File $file, ProjectFile $row): string
    {
        $projectId = (int) $project->getId();
        if (null !== $row->getParentFileId()) {
            return $this->rows->visibilityOf($projectId, $row->getParentFileId()) ?? ProjectFile::VISIBILITY_PRIVATE;
        }
        if (\in_array($row->getOrigin(), [ProjectFile::ORIGIN_CHAT, ProjectFile::ORIGIN_MADE], true)) {
            return $this->privacy->ofChat($project, $row->getChatId(), $row->getAddedBy())->visibility;
        }
        if (\in_array($file->getSource(), [ProjectSourceService::SOURCE_FILE, ProjectSourceService::SOURCE_LINK, ProjectSourceService::SOURCE_TEXT], true)) {
            return ProjectFile::VISIBILITY_PROJECT;
        }

        return $this->visibility->isOnlyInPrivateChats($projectId, (int) $file->getId()) ? ProjectFile::VISIBILITY_PRIVATE : ProjectFile::VISIBILITY_PROJECT;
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
