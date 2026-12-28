<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Service\File\FileFailure;
use App\Service\File\FileGroupDeletionService;
use App\Service\File\FileUploadService;
use App\Service\Project\File\ProjectFileQueue;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\File\ProjectSourcePresenter;
use App\Service\Project\File\UploadRefusal;
use App\Service\Research\UrlContentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The sources of a project: files, links and pasted text. A source is an
 * ordinary file row under the project's knowledge folder
 * (`BFILES.BGROUPKEY`), indexed once when it is added. A chat in the project
 * searches that index; it never reads the source again.
 *
 * A link is a snapshot of the page when it was added. `refresh` fetches it
 * again into the same row. A link that cannot be read is kept as a `failed`
 * row with the reason, so the person sees it and can remove or retry it.
 * A picture, film or recording is stored unread; `refresh` reads it.
 * Pages are read hop by hop, and every redirect target passes the SSRF guard.
 */
final readonly class ProjectSourceService
{
    public const SOURCE_LINK = 'project_link';
    public const SOURCE_TEXT = 'project_text';
    public const SOURCE_FILE = 'project_file';

    private const TITLE_MAX = 200;
    private const TEXT_MAX_CHARS = 500000;
    private const LINK_MAX_CHARS = 200000;

    public function __construct(
        private FileRepository $files,
        private FileUploadService $uploads,
        private UrlContentService $urls,
        private ProjectSourceIndexer $indexer,
        private FileGroupDeletionService $deletion,
        private EntityManagerInterface $em,
        private ProjectFileRows $rows,
        private ProjectFileRepository $projectFiles,
        private ProjectSourcePresenter $presenter,
        private ProjectFileQueue $queue,
    ) {
    }

    /**
     * One part of the files, the newest first ({@see ProjectSourcePresenter::next()}).
     *
     * @return list<ProjectSource>
     */
    public function list(Project $project, ?int $before = null): array
    {
        return $this->presenter->list($project, $before);
    }

    /**
     * @param list<UploadedFile> $uploaded
     *
     * @return array{added: list<ProjectSource>, errors: list<array{filename: string, error: string, code: string, resetAt?: int}>}
     */
    public function addFiles(Project $project, User $user, array $uploaded): array
    {
        $this->rows->assertRoom($project, \count($uploaded));
        $result = $this->uploads->uploadBatch($uploaded, $user, $project->getGroupKey(), 'full');

        $changed = [];
        foreach ($result['files'] as $row) {
            $id = \is_array($row) ? ($row['id'] ?? $row['file_id'] ?? null) : null;
            $file = \is_int($id) ? $this->files->find($id) : null;
            if ($file instanceof File && $file->getUserId() === $project->getUserId()) {
                $file->setSource(self::SOURCE_FILE);
                $changed[] = [$file, $this->rows->record($project, $file, (int) $user->getId())];
            }
        }
        $this->em->flush();
        $this->queue->addedAll($project, $changed);
        $added = [] === $changed ? [] : $this->presenter->presentAll($project, $changed);

        return ['added' => $added, 'errors' => $this->refusals($result['errors'], $user)];
    }

    public function addLink(Project $project, User $user, string $url): ProjectSource
    {
        $url = trim($url);
        if ('' === $url || !preg_match('#^https?://#i', $url)) {
            throw ProjectException::invalid('url must start with http:// or https://');
        }
        $this->rows->assertRoom($project, 1);
        $this->indexer->assertRate($user);

        $file = $this->newRow($project, $url, self::SOURCE_LINK, 'link')->setSourceId($url);
        $this->em->persist($file);
        $this->em->flush();
        $this->rows->record($project, $file, (int) $user->getId());
        $this->em->flush();

        return $this->fillLink($file, $user, $project);
    }

    public function addText(Project $project, User $user, string $title, string $text): ProjectSource
    {
        $title = trim($title);
        if ('' === $title || mb_strlen($title) > self::TITLE_MAX) {
            throw ProjectException::invalid('title must be 1 to '.self::TITLE_MAX.' characters');
        }
        if ('' === trim($text)) {
            throw ProjectException::invalid('text must not be empty');
        }
        if (mb_strlen($text) > self::TEXT_MAX_CHARS) {
            throw ProjectException::invalid('text is longer than '.self::TEXT_MAX_CHARS.' characters', ProjectException::TEXT_TOO_LONG);
        }
        $this->rows->assertRoom($project, 1);
        $this->indexer->assertRate($user);
        $this->indexer->assertStorage($user, \strlen($text));

        $file = $this->newRow($project, $title, self::SOURCE_TEXT, 'text');
        $this->em->persist($file);
        $this->em->flush();
        $row = $this->rows->record($project, $file, (int) $user->getId());
        $this->em->flush();
        $this->indexer->index($file, $user, $project, $text, $title);
        $this->queue->added($project, $file, $row);

        return $this->present($project, $file);
    }

    /**
     * Reads a source again: a link is fetched again; a file that was never
     * read (a picture, film or recording) or could not be read is read now.
     * Over the person's limit or budget the file stays as it was (429).
     */
    public function refresh(Project $project, User $user, int $fileId): ProjectSource
    {
        $file = $this->find($project, $fileId);
        if (self::SOURCE_LINK === $file->getSource()) {
            $this->indexer->assertRate($user);

            return $this->fillLink($file, $user, $project);
        }

        $state = $this->present($project, $file)->state;
        if (self::SOURCE_TEXT === $file->getSource()
            || !\in_array($state, [ProjectSource::STATE_UNREAD, ProjectSource::STATE_FAILED], true)
        ) {
            throw ProjectException::invalid('Only a link, or a file that is unread or could not be read, can be read again');
        }

        $row = $this->rows->record($project, $file, (int) $user->getId());
        if (ProjectSource::STATE_UNREAD === $state && ProjectSourcePresenter::isFromChat($row)) {
            // Indexing its own text costs nothing. A file without text is
            // read first, and the background reader that is over the limit or
            // the budget leaves it unread without a word: say it here.
            if ('' === trim($file->getFileText())) {
                if ($file->isMedia()) {
                    $this->indexer->assertRate($user);
                }
                $this->indexer->assertBudget($user);
            }
            $this->queue->arrived($project, $file, $row);

            return $this->present($project, $file);
        }
        $this->indexer->assertRate($user);
        $this->indexer->assertBudget($user);
        $result = $this->uploads->describeVectorizeAndSort($file, $user);
        if (!$result['success']) {
            if ('rate_limited' === ($result['errorType'] ?? null)) {
                throw ProjectException::rateLimited($this->indexer->freeAgainAt($user));
            }
            $this->indexer->fail($file, $result['error'] ?? 'The file could not be read');
        }
        $this->queue->added($project, $file);

        return $this->present($project, $file);
    }

    /**
     * "Read now" for every file of the project that waits unread.
     *
     * @return int how many files went to the background reader
     */
    public function readAll(Project $project, User $user): int
    {
        return $this->queue->readAll($project, $user);
    }

    public function remove(Project $project, int $fileId): void
    {
        $this->deletion->deleteFile($project->getUserId(), $this->find($project, $fileId));
    }

    public function find(Project $project, int $fileId): File
    {
        $file = $this->files->find($fileId);
        if (!$file instanceof File
            || $file->getUserId() !== $project->getUserId()
            || $file->getGroupKey() !== $project->getGroupKey()
        ) {
            throw ProjectException::notFound('Source');
        }

        return $file;
    }

    /**
     * The files an upload refused, each with the reason the page says.
     *
     * @param array<mixed> $errors
     *
     * @return list<array{filename: string, error: string, code: string, resetAt?: int}>
     */
    private function refusals(array $errors, User $user): array
    {
        $refusals = [];
        foreach ($errors as $error) {
            if (\is_array($error)) {
                $message = \is_string($error['error'] ?? null) ? $error['error'] : 'Upload failed';
                $refusals[] = [
                    'filename' => \is_string($error['filename'] ?? null) ? $error['filename'] : '',
                    'error' => $message,
                    'code' => UploadRefusal::codeOf($message),
                ];
            }
        }
        $overLimit = array_keys(array_column($refusals, 'code'), UploadRefusal::RATE, true);
        $resetAt = [] === $overLimit ? null : $this->indexer->freeAgainAt($user);
        if (null !== $resetAt) {
            foreach ($overLimit as $key) {
                $refusals[$key]['resetAt'] = $resetAt;
            }
        }

        return $refusals;
    }

    /**
     * Reads the page into the row. A first read that fails leaves a failed
     * row with the reason; a refresh that fails keeps the earlier snapshot
     * and answers with the reason instead.
     */
    private function fillLink(File $file, User $user, Project $project): ProjectSource
    {
        $hasSnapshot = '' !== $file->getFilePath() && File::VECTOR_STATE_VECTORIZED === $file->getVectorState();
        $page = $this->urls->fetchForReading((string) $file->getSourceId(), self::LINK_MAX_CHARS);
        if (!$page->success || '' === trim($page->extractedText)) {
            $reason = ProjectException::upstream($page->error ?? 'The page has no readable text');

            return $this->failLink($project, $file, $hasSnapshot, $reason, $page->success ? FileFailure::PAGE_NO_TEXT : FileFailure::ofPage($page->blockedReason));
        }
        try {
            $this->indexer->assertStorage($user, \strlen($page->extractedText));
        } catch (ProjectException $e) {
            return $this->failLink($project, $file, $hasSnapshot, $e, FileFailure::STORAGE_FULL);
        }

        $title = '' !== trim($page->title) ? trim($page->title) : $page->hostname;
        $file->setFileName(mb_substr($title, 0, 250));
        $file->setOriginalName((string) $file->getSourceId());
        $this->indexer->index($file, $user, $project, $page->extractedText, $title);
        $this->queue->added($project, $file);

        return $this->present($project, $file);
    }

    private function failLink(Project $project, File $file, bool $hasSnapshot, ProjectException $reason, string $failure): ProjectSource
    {
        if ($hasSnapshot) {
            throw $reason;
        }
        $this->indexer->fail($file, $reason->getMessage(), $failure);

        return $this->present($project, $file);
    }

    private function newRow(Project $project, string $name, string $source, string $kind): File
    {
        return (new File())
            ->setUserId($project->getUserId())
            ->setFilePath('')
            ->setFileType('txt')
            ->setFileName(mb_substr($name, 0, 250))
            ->setFileSize(0)
            ->setFileMime('text/plain')
            ->setFileText('')
            ->setGroupKey($project->getGroupKey())
            ->setSource($source)
            ->setOriginKind($kind)
            ->setStatus('uploaded');
    }

    private function present(Project $project, File $file): ProjectSource
    {
        return $this->presenter->present($file, $this->projectFiles->findInProject((int) $project->getId(), (int) $file->getId()));
    }
}
