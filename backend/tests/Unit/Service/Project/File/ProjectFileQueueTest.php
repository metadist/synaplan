<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Message\ProcessProjectFile;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Service\Project\File\ProjectFileQueue;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\File\ProjectSourcePresenter;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectSource;
use App\Service\Project\ProjectSourceService;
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

    public function testAFilePlacedByAPersonIsNotMarkedAsSorting(): void
    {
        $file = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf');
        $file->markVectorized();
        $row = (new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7))->placeByPerson('Offers');

        $this->queue([], $this->createStub(ProjectFileRows::class), true)->added($this->project(), $file, $row);

        self::assertNull($row->getReadQueuedAt());
        self::assertFalse($this->presenter()->present($file, $row)->place->sorting);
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
        $repo->method('findByUserAndGroupKey')->willReturn($files);
        $rows = $this->createStub(ProjectFileRepository::class);
        $rows->method('byFileInProject')->willReturn([]);
        $rates = $this->createStub(RateLimitService::class);
        $rates->method('checkLimit')->willReturn(['allowed' => true]);
        $rates->method('checkCostBudget')->willReturn(['allowed' => $allowed]);

        return new ProjectFileQueue($bus, $rows, $repo, $rates, $this->createStub(EntityManagerInterface::class), $recorder);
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
        return new ProjectSourcePresenter($this->createStub(FileRepository::class), $this->createStub(ProjectFileRepository::class));
    }
}
