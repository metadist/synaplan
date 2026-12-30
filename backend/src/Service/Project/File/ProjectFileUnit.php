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

/**
 * One project file in the background (`03` §20.4): read it if it waits
 * unread, then sort it. The attachments of a mail are not sorted on their
 * own; they follow the mail into its group. A row a person placed is never
 * changed. The file is looked up by owner and folder of the project, so a
 * stale or forged message reaches nothing else.
 */
final readonly class ProjectFileUnit
{
    public function __construct(
        private ProjectRepository $projects,
        private FileRepository $files,
        private ProjectFileRepository $rows,
        private ProjectFileRows $recorder,
        private UserRepository $users,
        private ProjectFileReader $reader,
        private ProjectFilePlacer $placer,
        private ProjectFileQueue $queue,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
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
            $this->logger->warning('ProjectFileUnit: the file was left as it was', ['file' => $fileId, 'error' => $e->getMessage()]);
        } finally {
            $this->reader->release($row);
        }
    }

    private function work(Project $project, File $file, ProjectFile $row, User $user): void
    {
        if (ProjectSourcePresenter::needsReading($file, $row) && !$this->reader->read($project, $file, $row, $user)) {
            return;
        }
        if (File::VECTOR_STATE_VECTORIZED !== $file->getVectorState() && !$this->reader->index($project, $file, $row, $user)) {
            return;
        }
        $this->placer->place($project, $file, $row, $user);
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
