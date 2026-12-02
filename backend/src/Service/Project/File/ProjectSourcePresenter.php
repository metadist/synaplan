<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Service\Project\ProjectSource;
use App\Service\Project\ProjectSourcePlace;
use App\Service\Project\ProjectSourceService;

/**
 * The files list of a project. Two queries whatever the number of files
 * (G31): the files of the project's folder and their project rows. A mail's
 * attachments are counted from the same list.
 */
final readonly class ProjectSourcePresenter
{
    public function __construct(
        private FileRepository $files,
        private ProjectFileRepository $rows,
    ) {
    }

    /**
     * @return list<ProjectSource>
     */
    public function list(Project $project): array
    {
        $files = $this->files->findByUserAndGroupKey($project->getUserId(), $project->getGroupKey());
        $rows = $this->rows->byFileInProject((int) $project->getId());
        $attachments = self::attachments($files, $rows);

        $out = [];
        foreach ($files as $file) {
            $id = (int) $file->getId();
            $out[] = $this->present($file, $rows[$id] ?? null, $attachments[$id] ?? 0);
        }
        usort($out, static fn (ProjectSource $a, ProjectSource $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return $out;
    }

    /**
     * One file as the list shows it, with the number of its attachments in
     * the project, so a moved mail does not answer with none.
     */
    public function presentInProject(Project $project, File $file, ?ProjectFile $row = null): ProjectSource
    {
        return $this->presentAll($project, [[$file, $row]])[0];
    }

    /**
     * Files just added or changed, each as the list shows it. Two queries for
     * all of them, so an uploaded mail answers with the attachments that came
     * in with it.
     *
     * @param non-empty-list<array{0: File, 1: ?ProjectFile}> $changed
     *
     * @return non-empty-list<ProjectSource>
     */
    public function presentAll(Project $project, array $changed): array
    {
        $rows = $this->rows->byFileInProject((int) $project->getId());
        $attachments = self::attachments($this->files->findByUserAndGroupKey($project->getUserId(), $project->getGroupKey()), $rows);

        return array_map(function (array $pair) use ($rows, $attachments): ProjectSource {
            [$file, $row] = $pair;
            $id = (int) $file->getId();

            return $this->present($file, $row ?? $rows[$id] ?? null, $attachments[$id] ?? 0);
        }, $changed);
    }

    public function present(File $file, ?ProjectFile $row = null, int $attachments = 0): ProjectSource
    {
        $failed = File::VECTOR_STATE_FAILED === $file->getVectorState() || 'failed' === $file->getStatus() || 'error' === $file->getStatus();
        $ready = !$failed && File::VECTOR_STATE_VECTORIZED === $file->getVectorState();
        $source = $file->getSource();
        $isLink = ProjectSourceService::SOURCE_LINK === $source;
        $id = (int) $file->getId();

        return new ProjectSource(
            $id,
            $file->getFileName(),
            $isLink ? ProjectSource::KIND_LINK : (ProjectSourceService::SOURCE_TEXT === $source ? ProjectSource::KIND_TEXT : ProjectSource::KIND_FILE),
            $failed ? ProjectSource::STATE_FAILED : ($ready ? ProjectSource::STATE_READY : self::waiting($file)),
            $failed ? ('' !== $file->getFileText() ? $file->getFileText() : null) : null,
            $isLink ? $file->getSourceId() : null,
            $isLink && $ready ? $file->getUpdatedAt() : null,
            $file->getFileSize(),
            $file->getCreatedAt(),
            new ProjectSourcePlace(
                $row?->getGroup(),
                $row?->getSummary(),
                $row?->getOrigin() ?? ProjectFileRows::originOf($file),
                $row?->getParentFileId() ?? ProjectFileRows::parentOf($file),
                $attachments,
                $failed ? null : MailHead::of($file->getFileType(), $file->getFileText()),
                $row?->getTakenAt()?->format(\DATE_ATOM),
                null !== $file->getThumbPath() ? '/api/v1/files/'.$id.'/thumb' : null,
            ),
        );
    }

    /**
     * @param iterable<File>          $files
     * @param array<int, ProjectFile> $rows
     *
     * @return array<int, int> the number of attachments by the ID of their mail
     */
    private static function attachments(iterable $files, array $rows): array
    {
        $out = [];
        foreach ($files as $file) {
            $parent = ($rows[(int) $file->getId()] ?? null)?->getParentFileId() ?? ProjectFileRows::parentOf($file);
            if (null !== $parent) {
                $out[$parent] = ($out[$parent] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * A picture, film or recording is not read on upload: until someone reads
     * it, it waits as `unread`, so the row never spins on "Reading…" forever.
     */
    private static function waiting(File $file): string
    {
        return $file->isMedia() && 'uploaded' === $file->getStatus()
            ? ProjectSource::STATE_UNREAD
            : ProjectSource::STATE_READING;
    }
}
