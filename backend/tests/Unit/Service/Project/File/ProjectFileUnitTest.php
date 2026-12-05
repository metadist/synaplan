<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\File\ProjectFileQueue;
use App\Service\Project\File\ProjectFileReader;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\File\ProjectFileUnit;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * One file in the background: read when it waits unread, a person's group
 * never changed, attachments follow their mail (`04` PJ50, tests 2 and 3).
 */
final class ProjectFileUnitTest extends TestCase
{
    public function testAnUnreadPictureIsReadAndItsMarkCleared(): void
    {
        $picture = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('jpg')->setStatus('uploaded');
        $row = new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7);
        $reader = $this->createMock(ProjectFileReader::class);
        $reader->expects(self::once())->method('read')->willReturn(false);
        $reader->expects(self::once())->method('release')->with($row);

        $this->unit($picture, $row, $reader)->run(1, 2);
    }

    public function testAFileAnotherWorkerHoldsIsLeftAlone(): void
    {
        $picture = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('jpg')->setStatus('uploaded');
        $row = new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7);
        $row->setReadQueuedAt(time());
        $store = new InMemoryStore();
        $held = (new LockFactory($store))->createLock('project-file-unit-2');
        self::assertTrue($held->acquire());
        $reader = $this->createMock(ProjectFileReader::class);
        $reader->expects(self::never())->method('read');
        $reader->expects(self::never())->method('release');

        $this->unit($picture, $row, $reader, null, null, null, new LockFactory($store))->run(1, 2);

        self::assertNotNull($row->getReadQueuedAt());
    }

    public function testAReadFileIsNotReadAgain(): void
    {
        $reader = $this->createMock(ProjectFileReader::class);
        $reader->expects(self::never())->method('read');

        $this->unit($this->readFile('a.pdf', 'text'), new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7), $reader)->run(1, 2);
    }

    public function testAReaderThatThrowsLeavesTheFileAndClearsTheMark(): void
    {
        $picture = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('jpg')->setStatus('uploaded');
        $row = new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7);
        $reader = $this->createMock(ProjectFileReader::class);
        $reader->method('read')->willThrowException(new \RuntimeException('provider down'));
        $reader->expects(self::once())->method('release')->with($row);

        $this->unit($picture, $row, $reader)->run(1, 2);
    }

    public function testAFileOfAnotherAccountOrFolderIsNotTouched(): void
    {
        $reader = $this->createMock(ProjectFileReader::class);
        $reader->expects(self::never())->method('read');
        $recorder = $this->createMock(ProjectFileRows::class);
        $recorder->expects(self::never())->method('record');

        $foreign = (new File())->setUserId(8)->setGroupKey('project:u-1')->setFileType('jpg')->setStatus('uploaded');
        $this->unit($foreign, new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7), $reader, $recorder)->run(1, 2);

        $otherFolder = (new File())->setUserId(7)->setGroupKey('project:other')->setFileType('jpg')->setStatus('uploaded');
        $this->unit($otherFolder, new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7), $reader, $recorder)->run(1, 2);
    }

    public function testAttachmentsFollowTheirMailIntoItsGroup(): void
    {
        $mail = $this->readFile('offer.eml', "From: a@example.com\nSubject: Offer")->setFileType('eml');
        $mailRow = (new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7))->placeByPerson('Offers');
        $attachment = $this->readFile('offer.pdf', 'Offer')->setSource(MailFileIntake::SOURCE)->setSourceId('0');
        $attachmentRow = new ProjectFile(0, 0, ProjectFile::ORIGIN_MAIL, 7, 0);
        $personRow = (new ProjectFile(0, 0, ProjectFile::ORIGIN_MAIL, 7, 0))->placeByPerson('Mine');

        $rows = $this->createStub(ProjectFileRepository::class);
        $rows->method('attachmentsInFolder')->willReturn([$attachment, $attachment]);
        $rows->method('findInProject')->willReturnOnConsecutiveCalls(null, $personRow);
        $recorder = $this->createStub(ProjectFileRows::class);
        $recorder->method('record')->willReturnOnConsecutiveCalls($mailRow, $attachmentRow);
        $queue = $this->createMock(ProjectFileQueue::class);
        $queue->expects(self::once())->method('added')->with(self::anything(), $attachment, $attachmentRow);

        $this->unit($mail, $mailRow, null, $recorder, $rows, $queue)->run(1, 2);

        self::assertSame('Offers', $attachmentRow->getGroup());
        self::assertNull($attachmentRow->getSummary());
        self::assertSame('Mine', $personRow->getGroup(), 'an attachment a person placed stays where it is');
    }

    public function testARowAPersonPlacedIgnoresAGroupNobodyTyped(): void
    {
        $row = (new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7))->placeByPerson(null);
        $row->sortByAi('Offers', 'A line');

        self::assertNull($row->getGroup());
        self::assertNull($row->getSummary());
        self::assertSame(ProjectFile::BY_PERSON, $row->getGroupBy());
    }

    private function readFile(string $name, string $text): File
    {
        $file = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf')->setFileName($name)->setFileText($text);
        $file->markVectorized();

        return $file;
    }

    private function unit(
        File $file,
        ProjectFile $row,
        ?ProjectFileReader $reader = null,
        ?ProjectFileRows $recorder = null,
        ?ProjectFileRepository $rows = null,
        ?ProjectFileQueue $queue = null,
        ?LockFactory $locks = null,
    ): ProjectFileUnit {
        $projects = $this->createStub(ProjectRepository::class);
        $projects->method('find')->willReturn(new Project(7, 'Flat', 'u-1', 'project:u-1'));
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($file);
        if (null === $recorder) {
            $recorder = $this->createStub(ProjectFileRows::class);
            $recorder->method('record')->willReturn($row);
        }
        if (null === $rows) {
            $rows = $this->createStub(ProjectFileRepository::class);
            $rows->method('attachmentsInFolder')->willReturn([]);
        }
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn(new User());

        return new ProjectFileUnit(
            $projects,
            $files,
            $rows,
            $recorder,
            $users,
            $reader ?? $this->createStub(ProjectFileReader::class),
            $queue ?? $this->createStub(ProjectFileQueue::class),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            $locks ?? new LockFactory(new InMemoryStore()),
        );
    }
}
