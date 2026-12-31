<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Model\FileIndexingRow;
use App\Model\FolderFile;
use App\Model\FolderFileOrigin;
use App\Model\FolderFileState;
use App\Model\ProjectFileViewer;
use App\Repository\FolderFileQuery;
use App\Repository\ProjectFileRepository;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectSource;
use App\Service\Project\ProjectSourceLink;
use App\Service\Project\ProjectSourcePlace;
use App\Service\Project\ProjectSourceService;

/**
 * The files list of a project. The number of queries does not depend on the
 * number of files (G31), and no query loads the text of a file.
 */
final readonly class ProjectSourcePresenter
{
    /** A hand-over to the reader older than this shows as unread again. */
    public const QUEUE_STALE_SECONDS = 6 * 3600;
    public const SORT_STALE_SECONDS = 600;
    /** The request that stores a file starts to read it well within this. */
    private const FRESH_SECONDS = 60;
    /** A reason is a sentence. */
    private const REASON_MAX = 500;

    public function __construct(
        private FolderFileQuery $files,
        private ProjectFileRepository $rows,
    ) {
    }

    /**
     * One part of the list, the newest files first.
     *
     * @param int|null               $before what {@see before()} read; null for the first part
     * @param ProjectFileViewer|null $viewer who reads the list; null when nobody else is in the project
     *
     * @return list<ProjectSource>
     */
    public function list(Project $project, ?int $before = null, ?ProjectFileViewer $viewer = null): array
    {
        $out = $this->sources($project, $this->files->part($project->getUserId(), $project->getGroupKey(), $before, $viewer), [], $viewer);
        usort($out, static fn (ProjectSource $a, ProjectSource $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return $out;
    }

    /**
     * What the part after this one is asked for with; null when this was the last.
     *
     * @param list<ProjectSource> $part
     */
    public static function next(array $part): ?string
    {
        return [] === $part || \count($part) < FolderFileQuery::PART ? null : (string) min(array_column($part, 'id'));
    }

    /**
     * What {@see next()} said, as a reader sends it back.
     *
     * @throws ProjectException 422 for anything else
     */
    public static function before(string $after): int
    {
        if (1 !== preg_match('/^[1-9]\d{0,17}$/D', $after)) {
            throw ProjectException::invalid('after must be the next of the part before');
        }

        return (int) $after;
    }

    /**
     * One file as the list shows it, with the number of its attachments in
     * the project, so a moved mail does not answer with none.
     */
    public function presentInProject(Project $project, File $file, ?ProjectFile $row = null, ?ProjectFileViewer $viewer = null): ProjectSource
    {
        return $this->presentAll($project, [[$file, $row]], $viewer)[0];
    }

    /**
     * Files just added or changed, each as the list shows it, so an uploaded
     * mail answers with the attachments that came in with it.
     *
     * @param non-empty-list<array{0: File, 1: ?ProjectFile}> $changed
     *
     * @return non-empty-list<ProjectSource>
     */
    public function presentAll(Project $project, array $changed, ?ProjectFileViewer $viewer = null): array
    {
        $known = [];
        foreach ($changed as [$file, $row]) {
            if (null !== $row) {
                $known[(int) $file->getId()] = $row;
            }
        }

        return $this->sources($project, array_map(static fn (array $pair): FolderFile => self::ofFolder($pair[0]), $changed), $known, $viewer);
    }

    /**
     * @param list<FolderFile>        $files
     * @param array<int, ProjectFile> $known rows the caller already holds, by file ID
     *
     * @return ($files is non-empty-list ? non-empty-list<ProjectSource> : list<ProjectSource>)
     */
    private function sources(Project $project, array $files, array $known = [], ?ProjectFileViewer $viewer = null): array
    {
        $projectId = (int) $project->getId();
        $ids = array_column($files, 'id');
        $rows = $known + $this->rows->byFiles($projectId, $ids);
        $withMails = $rows + $this->rows->mailsAndThoseAbove($projectId, self::mailsMissing($files, $rows));
        $attachments = $this->rows->attachmentCounts($projectId, $project->getUserId(), $project->getGroupKey(), MailFileIntake::SOURCE, $ids, $viewer);

        return array_map(fn (FolderFile $file): ProjectSource => $this->source(
            $file,
            $rows[$file->id] ?? null,
            $attachments[$file->id] ?? 0,
            self::waitsForMail($file, $withMails),
        ), $files);
    }

    /**
     * The mails of these files that are not among them: the list comes in
     * parts, and a mail can be in another one than its attachments.
     *
     * @param list<FolderFile>        $files
     * @param array<int, ProjectFile> $rows
     *
     * @return list<int>
     */
    private static function mailsMissing(array $files, array $rows): array
    {
        $missing = [];
        foreach ($files as $file) {
            $mail = self::mailOf($file, $rows[$file->id] ?? null);
            if (null !== $mail && !isset($rows[$mail])) {
                $missing[$mail] = $mail;
            }
        }

        return array_values($missing);
    }

    private static function mailOf(FolderFile $file, ?ProjectFile $row): ?int
    {
        return $row?->getParentFileId() ?? ProjectFileRows::parentOf($file->origin->source, $file->origin->sourceId);
    }

    /**
     * One file on its own, without a look at the rest of the project: an
     * attachment does not say here that it still waits for its mail
     * ({@see presentInProject()} does).
     */
    public function present(File $file, ?ProjectFile $row = null, int $attachments = 0): ProjectSource
    {
        return $this->source(self::ofFolder($file), $row, $attachments, false);
    }

    private static function ofFolder(File $file): FolderFile
    {
        return new FolderFile(
            (int) $file->getId(),
            $file->getFileName(),
            $file->getFileType(),
            new FolderFileState($file->getStatus(), $file->getVectorState(), $file->getFailure()),
            new FolderFileOrigin($file->getSource(), $file->getSourceId(), $file->getOriginKind()),
            $file->getFileSize(),
            $file->getCreatedAt(),
            $file->getUpdatedAt(),
            null !== $file->getThumbPath(),
            $file->getFileText(),
        );
    }

    /**
     * @param bool $waitsForMail the file is an attachment whose mail is still being sorted ({@see waitsForMail()})
     */
    private function source(FolderFile $file, ?ProjectFile $row, int $attachments, bool $waitsForMail): ProjectSource
    {
        $failed = File::couldNotBeRead($file->state->status, $file->state->vectorState);
        $ready = !$failed && File::VECTOR_STATE_VECTORIZED === $file->state->vectorState;
        $source = $file->origin->source;
        $isLink = ProjectSourceService::SOURCE_LINK === $source;

        return new ProjectSource(
            $file->id,
            $file->name,
            $isLink ? ProjectSource::KIND_LINK : (ProjectSourceService::SOURCE_TEXT === $source ? ProjectSource::KIND_TEXT : ProjectSource::KIND_FILE),
            self::state($file, $row, $failed, $ready),
            // Only this status has the reason in place of the text.
            'failed' === $file->state->status && '' !== $file->text ? mb_substr($file->text, 0, self::REASON_MAX) : null,
            new ProjectSourceLink(
                $isLink ? $file->origin->sourceId : null,
                $isLink && $ready ? $file->updatedAt : null,
            ),
            $file->size,
            $file->createdAt,
            new ProjectSourcePlace(
                $row?->getGroup(),
                $row?->getSummary(),
                $row?->getOrigin() ?? ProjectFileRows::originOf($source),
                self::mailOf($file, $row),
                $attachments,
                $failed ? null : MailHead::of($file->type, $file->text),
                $row?->getTakenAt()?->format(\DATE_ATOM),
                $file->hasThumb ? '/api/v1/files/'.$file->id.'/thumb' : null,
                $ready && (self::isSorting($row) || $waitsForMail),
                $row?->getCalendarOutcome(),
            ),
            $failed ? $file->state->failure : null,
        );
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
     * @param array<int, ProjectFile> $rows of the file and of every mail above it, by file ID
     */
    private static function waitsForMail(FolderFile $file, array $rows): bool
    {
        $row = $rows[$file->id] ?? null;
        if (null !== $row && (ProjectFile::BY_AI !== $row->getGroupBy() || null !== $row->getGroup())) {
            return false;
        }
        $fresh = time() - self::SORT_STALE_SECONDS;
        $seen = [$file->id => true];
        $parent = self::mailOf($file, $row);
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

    private static function state(FolderFile $file, ?ProjectFile $row, bool $failed, bool $ready): string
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
     * with "Read now". And for every other file that nobody reads any more:
     * the process that read it died, or an older version left it like that.
     */
    public static function isUnread(File|FolderFile $file, ?ProjectFile $row): bool
    {
        $file = $file instanceof File ? self::ofFolder($file) : $file;
        if (self::isBeingRead($file->state->status)
            || (!self::isUnreadMedia($file) && !self::waitsFromChat($file, $row) && !self::isLeftBehind($file))
        ) {
            return false;
        }
        $queuedAt = $row?->getReadQueuedAt();

        return null === $queuedAt || $queuedAt < time() - self::QUEUE_STALE_SECONDS;
    }

    /** A request or a worker is at it; the reaper ends a file that says so for too long. */
    public static function isBeingRead(string $status): bool
    {
        return \in_array($status, ['extracting', FileIndexingRow::STATUS], true);
    }

    /**
     * Whether the background unit reads the file from its stored original. A
     * document from a chat has its text already and only goes into the index.
     */
    public static function needsReading(File $file, ProjectFile $row): bool
    {
        return self::isUnread($file, null) && (self::isUnreadMedia(self::ofFolder($file)) || !self::isFromChat($row));
    }

    private static function isUnreadMedia(FolderFile $file): bool
    {
        return $file->isMedia() && 'uploaded' === $file->state->status;
    }

    private static function isLeftBehind(FolderFile $file): bool
    {
        return \in_array($file->state->vectorState, [File::VECTOR_STATE_NONE, File::VECTOR_STATE_PENDING], true)
            && !File::couldNotBeRead($file->state->status, $file->state->vectorState)
            && $file->updatedAt < time() - self::FRESH_SECONDS;
    }

    public static function isFromChat(?ProjectFile $row): bool
    {
        return null !== $row && \in_array($row->getOrigin(), [ProjectFile::ORIGIN_CHAT, ProjectFile::ORIGIN_MADE], true);
    }

    private static function waitsFromChat(FolderFile $file, ?ProjectFile $row): bool
    {
        return self::isFromChat($row) && File::VECTOR_STATE_VECTORIZED !== $file->state->vectorState;
    }
}
