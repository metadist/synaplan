<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Service\File\Mail\MailFileIntake;
use App\Service\File\Mail\MailFilesConfig;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * One project file in the background (`03` §20.4): read it if it waits
 * unread. The attachments of a mail get their rows and follow the mail into
 * its group. A row a person placed is never changed. The file is looked up
 * by owner and folder of the project, so a stale or forged message reaches
 * nothing else. One file is never worked on by two workers at once: a second
 * message for it waits for nothing and leaves, so nobody pays twice for one
 * read.
 */
final readonly class ProjectFileUnit
{
    private const LOCK_PREFIX = 'project-file-unit-';
    private const LOCK_SECONDS = 900;

    public function __construct(
        private ProjectRepository $projects,
        private FileRepository $files,
        private ProjectFileRepository $rows,
        private ProjectFileRows $recorder,
        private UserRepository $users,
        private ProjectFileReader $reader,
        private ProjectFileQueue $queue,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private LockFactory $locks,
    ) {
    }

    public function run(int $projectId, int $fileId): void
    {
        $project = $this->projects->find($projectId);
        $file = $this->files->find($fileId);
        if (!$project instanceof Project || !$file instanceof File
            || $file->getUserId() !== $project->getUserId()
            || $file->getGroupKey() !== $project->getGroupKey()
        ) {
            return;
        }
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$fileId, self::LOCK_SECONDS);
        if (!$lock->acquire()) {
            return;
        }
        try {
            $this->em->refresh($file);
            $this->hold($project, $file);
        } finally {
            $lock->release();
        }
    }

    private function hold(Project $project, File $file): void
    {
        $row = $this->recorder->record($project, $file, $project->getUserId());
        $this->em->flush();
        $user = $this->users->find($row->getAddedBy()) ?? $this->users->find($project->getUserId());
        if (!$user instanceof User) {
            $this->reader->release($row);

            return;
        }

        try {
            $this->work($project, $file, $row, $user);
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectFileUnit: the file was left as it was', ['file' => $file->getId(), 'error' => $e->getMessage()]);
        } finally {
            $this->reader->release($row);
        }
    }

    private function work(Project $project, File $file, ProjectFile $row, User $user): void
    {
        if (ProjectSourcePresenter::isUnread($file, null) && !$this->reader->read($project, $file, $row, $user)) {
            return;
        }
        if (File::VECTOR_STATE_VECTORIZED !== $file->getVectorState()) {
            return;
        }
        if (MailFilesConfig::isMailExtension($file->getFileType())) {
            $this->follow($project, $file, $row);
        }
    }

    /**
     * The attachments of a mail join its group. Each one gets its row the
     * first time and one unit of its own: a picture is read, a mail inside
     * the mail passes the group on to its own attachments.
     */
    private function follow(Project $project, File $mail, ProjectFile $mailRow): void
    {
        $fresh = [];
        foreach ($this->rows->attachmentsInFolder($project->getUserId(), $project->getGroupKey(), (int) $mail->getId(), MailFileIntake::SOURCE) as $attachment) {
            $row = $this->rows->findInProject((int) $project->getId(), (int) $attachment->getId());
            if (!$row instanceof ProjectFile) {
                $row = $this->recorder->record($project, $attachment, $mailRow->getAddedBy());
                $fresh[] = [$attachment, $row];
            }
            $row->sortByAi($mailRow->getGroup(), $row->getSummary());
        }
        $this->em->flush();
        foreach ($fresh as [$attachment, $row]) {
            $this->queue->added($project, $attachment, $row);
        }
    }
}
