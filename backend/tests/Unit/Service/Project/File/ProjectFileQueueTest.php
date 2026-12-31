<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Message\ProcessProjectFile;
use App\Model\FolderFile;
use App\Model\FolderFileOrigin;
use App\Model\FolderFileState;
use App\Repository\FileRepository;
use App\Repository\FolderFileQuery;
use App\Repository\ProjectFileRepository;
use App\Service\Project\File\ProjectFileLane;
use App\Service\Project\File\ProjectFileQueue;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\File\ProjectSourcePresenter;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectSource;
use App\Service\Project\ProjectSourceService;
use App\Service\Project\Sharing\ProjectFileSight;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Pictures, films and recordings are always read, one unit each, with the
 * person's rate limit and budget as the brake (`04` PJ50, test 4).
 */
final class ProjectFileQueueTest extends TestCase
{
    /** @var list<object> */
    private array $sent = [];

    public function testOneHundredFiftyPhotosBecomeOneHundredFiftyUnits(): void
    {
        $photos = array_map(fn (): File => $this->photo(), range(1, 150));
        $rows = [];
        $recorder = $this->createStub(ProjectFileRows::class);
        $recorder->method('record')->willReturnCallback(static function (Project $p, File $f) use (&$rows): ProjectFile {
            return $rows[] = new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7);
        });

        $queued = $this->queue($photos, $recorder, true)->readAll($this->project(), new User());

        self::assertSame(150, $queued);
        self::assertCount(150, $this->sent);
        self::assertContainsOnlyInstancesOf(ProcessProjectFile::class, $this->sent);
        foreach ($rows as $row) {
            self::assertNotNull($row->getReadQueuedAt());
        }
    }

    public function testReadAllGoesThroughEveryPartOfALargeProject(): void
    {
        $photos = array_map(fn (): File => $this->photo(), range(1, FolderFileQuery::PART + 3));
        $recorder = $this->createStub(ProjectFileRows::class);
        $recorder->method('record')->willReturnCallback(static fn (): ProjectFile => new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7));

        self::assertSame(FolderFileQuery::PART + 3, $this->queue($photos, $recorder, true)->readAll($this->project(), new User()));
        self::assertCount(FolderFileQuery::PART + 3, $this->sent);
    }

    public function testOverTheBudgetReadAllAnswers429AndChangesNothing(): void
    {
        $recorder = $this->createMock(ProjectFileRows::class);
        $recorder->expects(self::never())->method('record');

        try {
            $this->queue([$this->photo()], $recorder, false)->readAll($this->project(), new User());
            self::fail('Over the budget nothing may be read');
        } catch (ProjectException $e) {
            self::assertSame(ProjectException::RATE_LIMITED, $e->getCode());
        }
        self::assertSame([], $this->sent);
    }

    public function testAnUploadedPictureWaitsAsReadingNotUnread(): void
    {
        $photo = $this->photo();
        $row = new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7);

        $this->queue([], $this->createStub(ProjectFileRows::class), true)->added($this->project(), $photo, $row);

        self::assertCount(1, $this->sent);
        self::assertSame(ProjectSource::STATE_READING, $this->presenter()->present($photo, $row)->state);
    }

    public function testAHandOverNobodyTookShowsUnreadAgain(): void
    {
        $row = (new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7))->setReadQueuedAt(time() - ProjectSourcePresenter::QUEUE_STALE_SECONDS - 1);

        self::assertSame(ProjectSource::STATE_UNREAD, $this->presenter()->present($this->photo(), $row)->state);
    }

    public function testAFileThatFailedIsNotHandedOver(): void
    {
        $file = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf')->setStatus('failed');
        $file->setVectorState(File::VECTOR_STATE_FAILED);

        $this->queue([], $this->createStub(ProjectFileRows::class), true)
            ->added($this->project(), $file, new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7));

        self::assertSame([], $this->sent);
    }

    public function testAFileThatWasReadGoesToTheSorter(): void
    {
        $file = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf');
        $file->markVectorized();

        $row = new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7);

        $this->queue([], $this->createStub(ProjectFileRows::class), true)->added($this->project(), $file, $row);

        self::assertCount(1, $this->sent);
        $shown = $this->presenter()->present($file, $row);
        self::assertSame(ProjectSource::STATE_READY, $shown->state, 'a read file is usable before it has a group');
        self::assertTrue($shown->place->sorting, 'the list keeps asking until the group lands');
        $row->setReadQueuedAt(time() - ProjectSourcePresenter::SORT_STALE_SECONDS - 1);
        self::assertFalse($this->presenter()->present($file, $row)->place->sorting, 'a sorter that never answers does not keep the list asking');
        $row->setReadQueuedAt(time())->placeByPerson(null);
        self::assertFalse($this->presenter()->present($file, $row)->place->sorting, 'a row a person emptied stops asking at once');
    }

    public function testADropIsMarkedWaitingAsAWholeBeforeTheFirstHandOver(): void
    {
        $drop = [];
        foreach ([1, 2, 3] as $id) {
            $file = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf');
            $file->markVectorized();
            (new \ReflectionProperty(File::class, 'id'))->setValue($file, $id);
            $drop[] = [$file, new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7)];
        }
        $failed = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf')->setStatus('failed');
        $failed->setVectorState(File::VECTOR_STATE_FAILED);
        $drop[] = [$failed, new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7)];

        $stored = false;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush')->willReturnCallback(function () use (&$stored): void {
            $stored = true;
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message) use (&$stored, $drop): Envelope {
            self::assertTrue($stored, 'the marks are stored before a worker can take the first file');
            foreach ([0, 1, 2] as $i) {
                self::assertNotNull($drop[$i][1]->getReadQueuedAt(), 'every file of the drop already waits');
            }
            $this->sent[] = $message;

            return new Envelope($message);
        });
        $rates = $this->createStub(RateLimitService::class);

        (new ProjectFileQueue(new ProjectFileLane($bus, $this->createStub(ProjectFileRepository::class)), $this->createStub(ProjectFileRepository::class), $this->createStub(FileRepository::class), $this->createStub(FolderFileQuery::class), $rates, $em, $this->createStub(ProjectFileRows::class), $this->createStub(ProjectFileSight::class)))
            ->addedAll($this->project(), $drop);

        self::assertCount(3, $this->sent, 'the failed file is not handed over');
        self::assertNull($drop[3][1]->getReadQueuedAt());
    }

    public function testAFilePlacedByAPersonIsNotMarkedAsSorting(): void
    {
        $file = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf');
        $file->markVectorized();
        $row = (new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7))->placeByPerson('Offers');

        $this->queue([], $this->createStub(ProjectFileRows::class), true)->added($this->project(), $file, $row);

        self::assertNull($row->getReadQueuedAt());
        self::assertFalse($this->presenter()->present($file, $row)->place->sorting);
    }

    public function testAMailInsideAMailIsMarkedUntilItHasPassedItsGroupOn(): void
    {
        $inner = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('eml');
        $inner->markVectorized();
        $innerRow = (new ProjectFile(0, 0, ProjectFile::ORIGIN_MAIL, 7, 41))->sortByAi('Offers', null);
        $pdf = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf');
        $pdf->markVectorized();
        $pdfRow = (new ProjectFile(0, 0, ProjectFile::ORIGIN_MAIL, 7, 41))->sortByAi('Offers', null);

        $this->queue([], $this->createStub(ProjectFileRows::class), true)->addedAll($this->project(), [[$inner, $innerRow], [$pdf, $pdfRow]]);

        self::assertCount(2, $this->sent);
        self::assertNotNull($innerRow->getReadQueuedAt(), 'its own attachments wait for this mark');
        self::assertFalse($this->presenter()->present($inner, $innerRow)->place->sorting, 'the mail itself has its group');
        self::assertNull($pdfRow->getReadQueuedAt(), 'an attachment that passes nothing on is not marked');
    }

    /**
     * @param list<File> $files
     */
    private function queue(array $files, ProjectFileRows $recorder, bool $allowed): ProjectFileQueue
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->sent[] = $message;

            return new Envelope($message);
        });
        $repo = $this->createStub(FileRepository::class);
        $repo->method('find')->willReturnCallback(static fn (int $id): ?File => $files[$id - 1] ?? null);
        $listed = array_map(self::listed(...), $files, array_keys($files));
        $folder = $this->createStub(FolderFileQuery::class);
        $folder->method('part')->willReturnCallback(static fn (int $userId, string $groupKey, ?int $before): array => \array_slice(
            array_filter(array_reverse($listed), static fn (FolderFile $file): bool => null === $before || $file->id < $before),
            0,
            FolderFileQuery::PART,
        ));
        $rows = $this->createStub(ProjectFileRepository::class);
        $rows->method('byFiles')->willReturn([]);
        $rates = $this->createStub(RateLimitService::class);
        $rates->method('checkLimit')->willReturn(['allowed' => true]);
        $rates->method('checkCostBudget')->willReturn(['allowed' => $allowed]);

        return new ProjectFileQueue(new ProjectFileLane($bus, $rows), $rows, $repo, $folder, $rates, $this->createStub(EntityManagerInterface::class), $recorder, $this->createStub(ProjectFileSight::class));
    }

    private static function listed(File $file, int $at): FolderFile
    {
        return new FolderFile(
            $at + 1,
            $file->getFileName(),
            $file->getFileType(),
            new FolderFileState($file->getStatus(), $file->getVectorState()),
            new FolderFileOrigin($file->getSource()),
            0,
            0,
            0,
            false,
        );
    }

    private function photo(): File
    {
        return (new File())->setUserId(7)->setGroupKey('project:u-1')->setSource(ProjectSourceService::SOURCE_FILE)
            ->setFileType('jpg')->setFileName('IMG_0001.jpg')->setFilePath('2026/12/a.jpg')->setStatus('uploaded');
    }

    private function project(): Project
    {
        return new Project(7, 'Flat', 'u-1', 'project:u-1');
    }

    private function presenter(): ProjectSourcePresenter
    {
        return new ProjectSourcePresenter($this->createStub(FolderFileQuery::class), $this->createStub(ProjectFileRepository::class));
    }
}
