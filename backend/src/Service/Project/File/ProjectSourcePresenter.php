<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Service\Project\ProjectSource;
use App\Service\Project\ProjectSourceLink;
use App\Service\Project\ProjectSourcePlace;
use App\Service\Project\ProjectSourceService;

/**
 * The files list of a project. Two queries whatever the number of files
 * (G31): the files of the project's folder and their project rows. A mail's
 * attachments are counted from the same list.
 */
final readonly class ProjectSourcePresenter
{
    /** A hand-over to the reader older than this shows as unread again. */
    public const QUEUE_STALE_SECONDS = 6 * 3600;
    public const SORT_STALE_SECONDS = 600;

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
            $row = $rows[$id] ?? null;
            $out[] = $this->source($file, $row, $attachments[$id] ?? 0, self::waitsForMail($file, $row, $rows));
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

            $row ??= $rows[$id] ?? null;

            return $this->source($file, $row, $attachments[$id] ?? 0, self::waitsForMail($file, $row, $rows));
        }, $changed);
    }

    /**
     * One file on its own, without a look at the rest of the project: an
     * attachment does not say here that it still waits for its mail
     * ({@see presentInProject()} does).
     */
    public function present(File $file, ?ProjectFile $row = null, int $attachments = 0): ProjectSource
    {
        return $this->source($file, $row, $attachments, false);
    }

    /**
     * @param bool $waitsForMail the file is an attachment whose mail is still being sorted ({@see waitsForMail()})
     */
    private function source(File $file, ?ProjectFile $row, int $attachments, bool $waitsForMail): ProjectSource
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
            self::state($file, $row, $failed, $ready),
            $failed ? ('' !== $file->getFileText() ? $file->getFileText() : null) : null,
            new ProjectSourceLink(
                $isLink ? $file->getSourceId() : null,
                $isLink && $ready ? $file->getUpdatedAt() : null,
            ),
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
                $ready && (self::isSorting($row) || $waitsForMail),
            ),
            $failed ? $file->getFailure() : null,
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
     * An attachment is not sorted on its own: it follows its mail into the
     * group the sorter gives the mail. While that mail, or a mail it sits in,
     * still waits for the sorter, the attachment without a group waits too,
     * so the list keeps asking until the group reaches it. The mail's mark
     * stays until it has passed the group on; a sorter that never answers
     * stops the asking after {@see SORT_STALE_SECONDS}, and an attachment a
     * person placed stops it at once. An attachment gets its own row only
     * when its mail passes the group on, so until then its mail is read from
     * the file.
     *
     * @param array<int, ProjectFile> $rows the project's rows by file ID
     */
    private static function waitsForMail(File $file, ?ProjectFile $row, array $rows): bool
    {
        if (null !== $row && (ProjectFile::BY_AI !== $row->getGroupBy() || null !== $row->getGroup())) {
            return false;
        }
        $fresh = time() - self::SORT_STALE_SECONDS;
        $seen = [(int) $file->getId() => true];
        $parent = $row?->getParentFileId() ?? ProjectFileRows::parentOf($file);
        while (null !== $parent && !isset($seen[$parent]) && isset($rows[$parent])) {
            $seen[$parent] = true;
            $queuedAt = $rows[$parent]->getReadQueuedAt();
            if (null !== $queuedAt && $queuedAt >= $fresh) {
                return true;
            }
            $parent = $rows[$parent]->getParentFileId();
        }

        return false;
    }

    private static function state(File $file, ?ProjectFile $row, bool $failed, bool $ready): string
    {
        if ($failed) {
            return ProjectSource::STATE_FAILED;
        }
        if ($ready) {
            return ProjectSource::STATE_READY;
        }

        return self::isUnread($file, $row) ? ProjectSource::STATE_UNREAD : ProjectSource::STATE_READING;
    }

    /**
     * A read file is ready: a chat can use it. While the sorter still decides
     * its group the row says `sorting` for a few minutes, so the list keeps
     * asking and shows the group when it lands. A sorter that never answers
     * does not keep the list asking longer, and a row a person placed or
     * emptied meanwhile stops asking at once: the sorter leaves it alone.
     */
    private static function isSorting(?ProjectFile $row): bool
    {
        $queuedAt = $row?->getReadQueuedAt();

        return null !== $queuedAt
            && $queuedAt >= time() - self::SORT_STALE_SECONDS
            && ProjectFile::BY_AI === $row->getGroupBy()
            && null === $row->getGroup();
    }

    /**
     * A picture, film or recording is not read on upload. While it waits for
     * the background reader it shows "Reading…"; when nothing will read it
     * (the budget stopped it, or the hand-over is older than a reader can
     * take) it is `unread` with "Read now", so a row never spins forever.
     * The same holds for a file a project chat dropped or made: it is
     * indexed in the background, and when that did not happen it waits
     * with "Read now".
     */
    public static function isUnread(File $file, ?ProjectFile $row): bool
    {
        $media = $file->isMedia() && 'uploaded' === $file->getStatus();
        if (!$media && !self::waitsFromChat($file, $row)) {
            return false;
        }
        $queuedAt = $row?->getReadQueuedAt();

        return null === $queuedAt || $queuedAt < time() - self::QUEUE_STALE_SECONDS;
    }

    public static function isFromChat(?ProjectFile $row): bool
    {
        return null !== $row && \in_array($row->getOrigin(), [ProjectFile::ORIGIN_CHAT, ProjectFile::ORIGIN_MADE], true);
    }

    private static function waitsFromChat(File $file, ?ProjectFile $row): bool
    {
        return self::isFromChat($row) && File::VECTOR_STATE_VECTORIZED !== $file->getVectorState();
    }
}
