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
use App\Service\Project\File\ProjectDropSorter;
use App\Service\Project\File\ProjectFilePlacer;
use App\Service\Project\File\ProjectFileQueue;
use App\Service\Project\File\ProjectFileReader;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\File\ProjectFileSorter;
use App\Service\Project\File\ProjectFileUnit;
use App\Service\Project\File\ProjectFolderFiles;
use App\Service\Project\File\ProjectSortReply;
use App\Service\Project\Sharing\ProjectFileSight;
use App\Service\Project\Sharing\ProjectMembers;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * One file in the background: read when it waits, sorted once read, a
 * person's group never changed, attachments follow their mail (`04` PJ50,
 * tests 2 and 3).
 */
final class ProjectFileUnitTest extends TestCase
{
    public function testAReadFileIsSortedIntoAGroupWithItsLine(): void
    {
        $file = $this->readFile('offer.pdf', 'Offer for the kitchen, 12,400 EUR.');
        $row = self::waiting();
        $sorter = $this->sorterAnswering('{"group":"Offers","summary":"Kitchen offer, 12,400 EUR."}');

        $this->unit($file, $row, $sorter)->run(1, 2);

        self::assertSame('Offers', $row->getGroup());
        self::assertSame('Kitchen offer, 12,400 EUR.', $row->getSummary());
        self::assertSame(ProjectFile::BY_AI, $row->getGroupBy());
    }

    public function testAGroupAPersonSetIsNeverChanged(): void
    {
        $row = (new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7))->placeByPerson('Mine');
        $sorter = $this->createMock(ProjectFileSorter::class);
        $sorter->expects(self::never())->method('decide');

        $this->unit($this->readFile('offer.pdf', 'Offer'), $row, $sorter)->run(1, 2);

        self::assertSame('Mine', $row->getGroup());
        self::assertNull($row->getSummary());
    }

    public function testUndoLeavesTheFileWithoutAGroupAndTheSorterAway(): void
    {
        $row = (new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7))->placeByPerson(null);
        $row->sortByAi('Offers', 'A line');

        self::assertNull($row->getGroup());
        self::assertNull($row->getSummary());
        self::assertSame(ProjectFile::BY_PERSON, $row->getGroupBy());
    }

    public function testNoAnswerKeepsAnEmptyGroupAndNothingFails(): void
    {
        $row = self::waiting();
        $sorter = $this->createStub(ProjectFileSorter::class);
        $sorter->method('decide')->willReturn(ProjectSortReply::none());

        $this->unit($this->readFile('a.pdf', 'text'), $row, $sorter)->run(1, 2);

        self::assertNull($row->getGroup());
        self::assertNull($row->getSummary());
    }

    public function testAnUnreadPictureIsReadFirstAndAPictureTheBudgetStoppedIsNotSorted(): void
    {
        $picture = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('jpg')->setStatus('uploaded');
        $reader = $this->createMock(ProjectFileReader::class);
        $reader->expects(self::once())->method('read')->willReturn(false);
        $sorter = $this->createMock(ProjectFileSorter::class);
        $sorter->expects(self::never())->method('decide');

        $this->unit($picture, new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7), $sorter, $reader)->run(1, 2);
    }

    public function testAReaderThatThrowsLeavesTheFileAndClearsTheMark(): void
    {
        $picture = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('jpg')->setStatus('uploaded');
        $row = new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7);
        $reader = $this->createMock(ProjectFileReader::class);
        $reader->method('read')->willThrowException(new \RuntimeException('provider down'));
        $reader->expects(self::once())->method('release')->with($row);

        $this->unit($picture, $row, $this->createStub(ProjectFileSorter::class), $reader)->run(1, 2);
    }

    public function testAFileOfAnotherAccountOrFolderIsNotTouched(): void
    {
        $sorter = $this->createMock(ProjectFileSorter::class);
        $sorter->expects(self::never())->method('decide');
        $recorder = $this->createMock(ProjectFileRows::class);
        $recorder->expects(self::never())->method('record');

        $foreign = $this->readFile('x.pdf', 'text')->setUserId(8);
        $this->unit($foreign, new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7), $sorter, null, $recorder)->run(1, 2);

        $otherFolder = $this->readFile('x.pdf', 'text')->setGroupKey('project:other');
        $this->unit($otherFolder, new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7), $sorter, null, $recorder)->run(1, 2);
    }

    public function testAttachmentsFollowTheirMailAndAreNotSortedAlone(): void
    {
        $mail = $this->readFile('offer.eml', "From: a@example.com\nSubject: Offer")->setFileType('eml');
        $mailRow = self::waiting();
        $attachment = $this->readFile('offer.pdf', 'Offer')->setSource(MailFileIntake::SOURCE)->setSourceId('0');
        $attachmentRow = new ProjectFile(0, 0, ProjectFile::ORIGIN_MAIL, 7, 0);
        $personRow = (new ProjectFile(0, 0, ProjectFile::ORIGIN_MAIL, 7, 0))->placeByPerson('Mine');

        $rows = $this->createStub(ProjectFileRepository::class);
        $rows->method('groupsInProject')->willReturn([]);
        $rows->method('attachmentsInFolder')->willReturn([$attachment, $attachment]);
        $rows->method('unplacedBy')->willReturn([]);
        $rows->method('otherFilesInFolder')->willReturn([]);
        $rows->method('findInProject')->willReturnOnConsecutiveCalls(null, $personRow);
        $recorder = $this->createStub(ProjectFileRows::class);
        $recorder->method('record')->willReturnOnConsecutiveCalls($mailRow, $attachmentRow);
        $queue = $this->createMock(ProjectFileQueue::class);
        $queue->expects(self::once())->method('added')->with(self::anything(), $attachment, $attachmentRow);

        $this->unit($mail, $mailRow, $this->sorterAnswering('{"group":"Offers","summary":"Mail with an offer"}'), null, $recorder, $rows, $queue)->run(1, 2);

        self::assertSame('Offers', $mailRow->getGroup());
        self::assertSame('Offers', $attachmentRow->getGroup());
        self::assertNull($attachmentRow->getSummary());
        self::assertSame('Mine', $personRow->getGroup());
    }

    public function testAnAttachmentOnItsOwnIsNotSorted(): void
    {
        $sorter = $this->createMock(ProjectFileSorter::class);
        $sorter->expects(self::never())->method('decide');

        $this->unit($this->readFile('a.pdf', 'text'), new ProjectFile(0, 0, ProjectFile::ORIGIN_MAIL, 7, 99), $sorter)->run(1, 2);
    }

    public function testAFileNobodyHandedToTheSorterIsNotSorted(): void
    {
        $sorter = $this->createMock(ProjectFileSorter::class);
        $sorter->expects(self::never())->method('decide');

        $this->unit($this->readFile('a.pdf', 'text'), new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7), $sorter)->run(1, 2);
    }

    private static function waiting(): ProjectFile
    {
        return (new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7))->setReadQueuedAt(time());
    }

    private function readFile(string $name, string $text): File
    {
        $file = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf')->setFileName($name)->setFileText($text);
        $file->markVectorized();

        return $file;
    }

    private function sorterAnswering(string $raw): ProjectFileSorter
    {
        $sorter = $this->createStub(ProjectFileSorter::class);
        $sorter->method('decide')->willReturn(ProjectSortReply::parse($raw, []));

        return $sorter;
    }

    private function unit(
        File $file,
        ProjectFile $row,
        ProjectFileSorter $sorter,
        ?ProjectFileReader $reader = null,
        ?ProjectFileRows $recorder = null,
        ?ProjectFileRepository $rows = null,
        ?ProjectFileQueue $queue = null,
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
            $rows->method('groupsInProject')->willReturn([]);
            $rows->method('otherFilesInFolder')->willReturn([]);
            $rows->method('unplacedBy')->willReturn([]);
            $rows->method('attachmentsInFolder')->willReturn([]);
        }
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn(new User());

        return new ProjectFileUnit(
            $projects,
            new ProjectFolderFiles($files, $rows, $this->ownerAlone()),
            $rows,
            $recorder,
            $users,
            $reader ?? $this->createStub(ProjectFileReader::class),
            new ProjectFilePlacer($sorter, $this->createStub(ProjectDropSorter::class), $rows, $files, new LockFactory(new InMemoryStore()), $this->createStub(EntityManagerInterface::class), $this->createStub(ProjectFileSight::class)),
            $queue ?? $this->createStub(ProjectFileQueue::class),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
        );
    }

    private function ownerAlone(): ProjectMembers
    {
        $members = $this->createStub(ProjectMembers::class);
        $members->method('has')->willReturnCallback(static fn (Project $project, int $userId): bool => $userId === $project->getUserId());

        return $members;
    }
}
