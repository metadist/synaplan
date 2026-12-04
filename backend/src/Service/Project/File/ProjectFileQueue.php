<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Message\ProcessProjectFile;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Service\File\Mail\MailFilesConfig;
use App\Service\Project\ProjectException;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Hands project files to the background unit ({@see ProcessProjectFile}):
 * a picture, film or recording that waits unread is read there. There is no
 * count per drop; the person's rate limit and budget are the brake (§0 #146).
 */
final readonly class ProjectFileQueue
{
    public function __construct(
        private MessageBusInterface $bus,
        private ProjectFileRepository $rows,
        private FileRepository $files,
        private RateLimitService $rates,
        private EntityManagerInterface $em,
        private ProjectFileRows $recorder,
    ) {
    }

    /**
     * After a file was added or read. A picture, film or recording that
     * waits unread goes to the background reader and its row says
     * "Reading…". A mail that was read gets a unit too, so its attachments
     * find their rows. Any other file needs nothing here.
     */
    public function added(Project $project, File $file, ?ProjectFile $row = null): void
    {
        $row ??= $this->rows->findInProject((int) $project->getId(), (int) $file->getId());
        if (!$row instanceof ProjectFile) {
            return;
        }
        if (ProjectSourcePresenter::isUnread($file, $row)) {
            $row->setReadQueuedAt(time());
            $this->em->flush();
        } elseif (File::VECTOR_STATE_VECTORIZED !== $file->getVectorState() || !MailFilesConfig::isMailExtension($file->getFileType())) {
            return;
        }
        $this->bus->dispatch(new ProcessProjectFile((int) $project->getId(), (int) $file->getId()));
    }

    /**
     * "Read now" for every unread file of the project. Over the person's
     * rate limit or budget nothing changes (429).
     *
     * @return int how many files went to the reader
     */
    public function readAll(Project $project, User $user): int
    {
        if (!($this->rates->checkLimit($user, 'FILE_ANALYSIS')['allowed'] ?? false)
            || !$this->rates->checkCostBudget($user)['allowed']
        ) {
            throw ProjectException::rateLimited('Your limit for reading files is used up for now');
        }
        $rows = $this->rows->byFileInProject((int) $project->getId());
        $queued = [];
        foreach ($this->files->findByUserAndGroupKey($project->getUserId(), $project->getGroupKey()) as $file) {
            $row = $rows[(int) $file->getId()] ?? null;
            if (ProjectSourcePresenter::isUnread($file, $row)) {
                $row ??= $this->recorder->record($project, $file, (int) $user->getId());
                $row->setReadQueuedAt(time());
                $queued[] = (int) $file->getId();
            }
        }
        $this->em->flush();
        foreach ($queued as $fileId) {
            $this->bus->dispatch(new ProcessProjectFile((int) $project->getId(), $fileId));
        }

        return \count($queued);
    }
}
