<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\FolderFileQuery;
use App\Repository\ProjectFileRepository;
use App\Service\File\FileUploadService;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\File\ProjectFileQueue;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\File\ProjectFolderFiles;
use App\Service\Project\File\ProjectSourcePresenter;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectSource;
use App\Service\Project\ProjectSourceIndexer;
use App\Service\Project\ProjectSourceService;
use App\Service\Project\Sharing\ProjectFileSight;
use App\Service\Project\Sharing\ProjectMembers;
use App\Service\Research\UrlContentResult;
use App\Service\Research\UrlContentService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ProjectSourceServiceTest extends TestCase
{
    public function testLinkThatAnswers403EndsAsFailedWithAReason(): void
    {
        $urls = $this->createStub(UrlContentService::class);
        $urls->method('fetchForReading')->willReturn(new UrlContentResult('https://example.com/a', '', '', 'example.com', false, 'HTTP 403', blockedReason: 'bot_blocked'));
        $indexer = $this->createMock(ProjectSourceIndexer::class);
        $indexer->expects(self::once())->method('fail')->willReturnCallback(static function (File $file, string $reason): void {
            $file->setStatus('failed')->setVectorState(File::VECTOR_STATE_FAILED)->setFileText($reason);
        });
        $indexer->expects(self::never())->method('index');

        $source = $this->service($urls, $indexer)->addLink($this->project(), self::person(), 'https://example.com/a');

        self::assertSame(ProjectSource::STATE_FAILED, $source->state);
        self::assertSame('HTTP 403', $source->reason);
        self::assertSame(ProjectSource::KIND_LINK, $source->kind);
    }

    public function testLinkIsReadInFullThroughTheGuardedReader(): void
    {
        $urls = $this->createMock(UrlContentService::class);
        $urls->expects(self::never())->method('fetch');
        $urls->expects(self::once())->method('fetchForReading')
            ->with('https://example.com/a', self::greaterThan(UrlContentService::DEFAULT_READ_TEXT_LENGTH))
            ->willReturn(new UrlContentResult('https://example.com/a', 'Body', 'Title', 'example.com', true));
        $indexer = $this->createMock(ProjectSourceIndexer::class);
        $indexer->expects(self::once())->method('index')->with(self::anything(), self::anything(), self::anything(), 'Body', 'Title');

        $this->service($urls, $indexer)->addLink($this->project(), self::person(), 'https://example.com/a');
    }

    public function testRateLimitStopsTheLinkBeforeAnyRowOrFetch(): void
    {
        $urls = $this->createMock(UrlContentService::class);
        $urls->expects(self::never())->method('fetchForReading');
        $indexer = $this->createStub(ProjectSourceIndexer::class);
        $indexer->method('assertRate')->willThrowException(ProjectException::rateLimited());
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');

        $this->expectExceptionCode(ProjectException::RATE_LIMITED);
        $this->service($urls, $indexer, $em)->addLink($this->project(), self::person(), 'https://example.com/a');
    }

    public function testFailedRefreshKeepsTheEarlierSnapshot(): void
    {
        $file = (new File())->setUserId(7)->setGroupKey('project:u-1')->setSource(ProjectSourceService::SOURCE_LINK)
            ->setSourceId('https://example.com/a')->setFilePath('2026/11/a.txt')->setFileText('old');
        $file->markVectorized();
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($file);
        $urls = $this->createStub(UrlContentService::class);
        $urls->method('fetchForReading')->willReturn(new UrlContentResult('https://example.com/a', '', '', 'example.com', false, 'HTTP 500'));
        $indexer = $this->createMock(ProjectSourceIndexer::class);
        $indexer->expects(self::never())->method('fail');

        try {
            $this->service($urls, $indexer, null, $files)->refresh($this->project(), self::person(), 1);
            self::fail('A failed refresh must answer with the reason');
        } catch (ProjectException $e) {
            self::assertSame(ProjectException::UPSTREAM, $e->getCode());
        }
        self::assertSame('old', $file->getFileText());
    }

    public function testAPictureNobodyHasReadYetIsUnreadNotReading(): void
    {
        $source = $this->presenter()->present($this->picture(), null);

        self::assertSame(ProjectSource::STATE_UNREAD, $source->state);
    }

    public function testAPictureBeingReadStillShowsReading(): void
    {
        $source = $this->presenter()->present($this->picture()->setStatus('extracting'), null);

        self::assertSame(ProjectSource::STATE_READING, $source->state);
    }

    public function testReadNowDescribesAnUnreadPictureInItsProject(): void
    {
        $picture = $this->picture();
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::once())->method('describeVectorizeAndSort')
            ->willReturnCallback(static function (File $file): array {
                $file->setFileText('A floor plan of a flat with three rooms.');
                $file->markVectorized();

                return ['success' => true, 'groupKey' => 'project:u-1'];
            });

        $source = $this->service($this->urlsNeverCalled(), $this->createStub(ProjectSourceIndexer::class), null, $this->filesFinding($picture), $uploads)
            ->refresh($this->project(), self::person(), 1);

        self::assertSame(ProjectSource::STATE_READY, $source->state);
        self::assertSame('project:u-1', $picture->getGroupKey());
    }

    public function testReadNowTriesAFailedFileAgain(): void
    {
        $picture = $this->picture()->setStatus('error');
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::once())->method('describeVectorizeAndSort')->willReturn(['success' => true]);

        $this->service($this->urlsNeverCalled(), $this->createStub(ProjectSourceIndexer::class), null, $this->filesFinding($picture), $uploads)
            ->refresh($this->project(), self::person(), 1);
    }

    public function testReadNowOverTheBudgetLeavesThePictureUnread(): void
    {
        $picture = $this->picture();
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('describeVectorizeAndSort')->willReturn(['success' => false, 'error' => 'Rate limit exceeded', 'errorType' => 'rate_limited']);

        try {
            $this->service($this->urlsNeverCalled(), $this->createStub(ProjectSourceIndexer::class), null, $this->filesFinding($picture), $uploads)
                ->refresh($this->project(), self::person(), 1);
            self::fail('Reading over the budget must answer 429');
        } catch (ProjectException $e) {
            self::assertSame(ProjectException::RATE_LIMITED, $e->getCode());
        }
        self::assertSame(ProjectSource::STATE_UNREAD, $this->presenter()->present($picture, null)->state);
    }

    public function testReadNowThatFindsNothingKeepsTheRowFailedWithTheReason(): void
    {
        $picture = $this->picture();
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('describeVectorizeAndSort')->willReturn(['success' => false, 'error' => 'Could not derive any searchable content from this file.', 'errorType' => 'empty_content']);
        $indexer = $this->createMock(ProjectSourceIndexer::class);
        $indexer->expects(self::once())->method('failRead')->willReturnCallback(static function (File $file, array $result): void {
            $file->setStatus('failed')->setVectorState(File::VECTOR_STATE_FAILED);
            $file->setFileText($result['error']);
        });

        $source = $this->service($this->urlsNeverCalled(), $indexer, null, $this->filesFinding($picture), $uploads)
            ->refresh($this->project(), self::person(), 1);

        self::assertSame(ProjectSource::STATE_FAILED, $source->state);
        self::assertSame('Could not derive any searchable content from this file.', $source->reason);
    }

    public function testAFileThatIsAlreadyReadIsNotReadAgain(): void
    {
        $picture = $this->picture();
        $picture->markVectorized();
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::never())->method('describeVectorizeAndSort');

        $this->expectExceptionCode(ProjectException::INVALID);
        $this->service($this->urlsNeverCalled(), $this->createStub(ProjectSourceIndexer::class), null, $this->filesFinding($picture), $uploads)
            ->refresh($this->project(), self::person(), 1);
    }

    public function testPastedTextThatCouldNotBeIndexedIsTriedAgain(): void
    {
        $text = (new File())->setUserId(7)->setGroupKey('project:u-1')->setSource(ProjectSourceService::SOURCE_TEXT)
            ->setFileType('txt')->setStatus('error');
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::once())->method('describeVectorizeAndSort')->willReturnCallback(static function (File $file): array {
            $file->markVectorized();

            return ['success' => true];
        });

        $source = $this->service($this->urlsNeverCalled(), $this->createStub(ProjectSourceIndexer::class), null, $this->filesFinding($text), $uploads)
            ->refresh($this->project(), self::person(), 1);

        self::assertSame(ProjectSource::STATE_READY, $source->state);
    }

    public function testAnUploadedMailAnswersWithTheAttachmentsThatCameInWithIt(): void
    {
        $mail = $this->withId((new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('eml')->setFileName('offer.eml'), 41);
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($mail);
        $rows = $this->createMock(ProjectFileRepository::class);
        $rows->expects(self::once())->method('attachmentCounts')
            ->with(self::anything(), 7, 'project:u-1', MailFileIntake::SOURCE, [41])
            ->willReturn([41 => 1]);
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('uploadBatch')->willReturn(['files' => [['id' => 41]], 'errors' => []]);

        $result = $this->service($this->urlsNeverCalled(), $this->createStub(ProjectSourceIndexer::class), files: $files, uploads: $uploads, rows: $rows)
            ->addFiles($this->project(), self::person(), [$this->createStub(UploadedFile::class)]);

        self::assertCount(1, $result['added']);
        self::assertSame(1, $result['added'][0]->toArray()['attachments']);
    }

    public function testEveryFileRefusedForTheLimitSaysWhenItIsFreeAgain(): void
    {
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('uploadBatch')->willReturn(['files' => [], 'errors' => [
            ['filename' => 'a.pdf', 'error' => 'Rate limit exceeded for FILE_ANALYSIS. Used: 10/10', 'code' => 'rate_limited', 'resetAt' => 1_800_000_000],
            ['filename' => 'b.zip', 'error' => 'File type not allowed: zip', 'code' => 'type_refused'],
            ['filename' => 'c.pdf', 'error' => 'Rate limit exceeded for FILE_ANALYSIS. Used: 10/10', 'code' => 'rate_limited', 'resetAt' => 1_800_000_000],
        ]]);

        $errors = $this->service($this->urlsNeverCalled(), $this->createStub(ProjectSourceIndexer::class), uploads: $uploads)
            ->addFiles($this->project(), self::person(), [$this->createStub(UploadedFile::class)])['errors'];

        self::assertSame(['rate_limited', 'type_refused', 'rate_limited'], array_column($errors, 'code'));
        self::assertSame([1_800_000_000, 1_800_000_000], array_column($errors, 'resetAt'));
        self::assertSame(['filename', 'error', 'code'], array_keys($errors[1]));
    }

    private function withId(File $file, int $id): File
    {
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, $id);

        return $file;
    }

    private function picture(): File
    {
        return (new File())->setUserId(7)->setGroupKey('project:u-1')->setSource(ProjectSourceService::SOURCE_FILE)
            ->setFileType('png')->setFileName('plan.png')->setFilePath('2026/12/plan.png')->setStatus('uploaded');
    }

    private function presenter(): ProjectSourcePresenter
    {
        return new ProjectSourcePresenter($this->createStub(FolderFileQuery::class), $this->createStub(ProjectFileRepository::class));
    }

    private function filesFinding(File $file): FileRepository
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($file);

        return $files;
    }

    private function urlsNeverCalled(): UrlContentService
    {
        $urls = $this->createMock(UrlContentService::class);
        $urls->expects(self::never())->method('fetchForReading');

        return $urls;
    }

    private function project(): Project
    {
        return new Project(7, 'Kitchen', 'u-1', 'project:u-1');
    }

    private static function person(): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 7);

        return $user;
    }

    private function service(
        UrlContentService $urls,
        ProjectSourceIndexer $indexer,
        ?EntityManagerInterface $em = null,
        ?FileRepository $files = null,
        ?FileUploadService $uploads = null,
        ?ProjectFileRepository $rows = null,
    ): ProjectSourceService {
        $projectFiles = $rows ?? $this->createStub(ProjectFileRepository::class);

        $members = $this->createStub(ProjectMembers::class);
        $members->method('has')->willReturnCallback(static fn (Project $project, int $userId): bool => $userId === $project->getUserId());

        return new ProjectSourceService(
            $files ?? $this->createStub(FileRepository::class),
            $uploads ?? $this->createStub(FileUploadService::class),
            $urls,
            $indexer,
            new ProjectFolderFiles($files ?? $this->createStub(FileRepository::class), $projectFiles, $members),
            $em ?? $this->createStub(EntityManagerInterface::class),
            $this->createStub(ProjectFileRows::class),
            new ProjectSourcePresenter($this->createStub(FolderFileQuery::class), $projectFiles),
            $this->createStub(ProjectFileQueue::class),
            $this->createStub(ProjectFileSight::class),
        );
    }
}
