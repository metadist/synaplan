<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\ProjectFileRepository;
use App\Service\Project\File\ProjectDropSorter;
use App\Service\Project\File\ProjectFilePlacer;
use App\Service\Project\File\ProjectFileSorter;
use App\Service\Project\File\ProjectSortContext;
use App\Service\Project\File\ProjectSortReply;
use App\Service\Project\File\ProjectSourcePresenter;
use App\Service\Project\Sharing\ProjectFileSight;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The first unit of a drop places every read file the same person added and
 * that still waits, in one call; a file on its own takes the single call
 * (`03` §20.4). Rows a person placed and rows nobody handed over stay out.
 */
final class ProjectFilePlacerTest extends TestCase
{
    public function testTheWaitingFilesOfTheDropArePlacedInOneCall(): void
    {
        $first = [self::file(1, 'offer.pdf'), self::row(1)];
        $second = [self::file(2, 'plan.pdf'), self::row(2)];
        $third = [self::file(3, 'photo.jpg'), self::row(3)];
        $byPerson = self::row(4)->placeByPerson(null);
        $waitedLong = [self::file(5, 'late.pdf'), self::row(5)->setReadQueuedAt(time() - ProjectSourcePresenter::SORT_STALE_SECONDS - 5)];
        $notHandedOver = new ProjectFile(6, 5, ProjectFile::ORIGIN_UPLOAD, 7);

        $drops = $this->createMock(ProjectDropSorter::class);
        $drops->expects(self::once())->method('decide')->willReturnCallback(function (User $user, array $files, ProjectSortContext $context): array {
            self::assertSame(['offer.pdf', 'plan.pdf', 'late.pdf', 'photo.jpg'], array_column($files, 'name'));
            self::assertSame(['Offers'], $context->groups);

            return [
                ProjectSortReply::parse('{"group":"Offers","summary":"Kitchen offer"}', []),
                ProjectSortReply::parse('{"group":"Plans","summary":"Floor plan"}', []),
                ProjectSortReply::parse('{"group":"Offers","summary":"Late offer"}', []),
                ProjectSortReply::none(),
            ];
        });
        $single = $this->createMock(ProjectFileSorter::class);
        $single->expects(self::never())->method('decide');
        $rows = $this->createMock(ProjectFileRepository::class);
        $rows->method('groupsInProject')->willReturn(['Offers']);
        $rows->method('unplacedBy')->with(5, 7, self::anything())->willReturn([$first[1], $second[1], $byPerson, $waitedLong[1], $notHandedOver, $third[1]]);
        $rows->expects(self::once())->method('otherFilesInFolder')->with(5, 7, 'project:u-1', [1, 2, 5, 3], self::anything())->willReturn([]);

        $this->placer($single, $drops, $rows, [1 => $first[0], 2 => $second[0], 3 => $third[0], 5 => $waitedLong[0]])->place(self::project(), $first[0], $first[1], new User());

        self::assertSame('Offers', $first[1]->getGroup());
        self::assertSame('Plans', $second[1]->getGroup());
        self::assertSame('Floor plan', $second[1]->getSummary());
        self::assertNull($third[1]->getGroup(), 'a file the answer left out waits for its own unit');
        self::assertNull($byPerson->getGroup());
        self::assertSame('Offers', $waitedLong[1]->getGroup(), 'a file whose unit waited longer than the list keeps asking is still placed');
        self::assertNull($notHandedOver->getGroup());
    }

    public function testAFileOnItsOwnTakesTheSingleCall(): void
    {
        $file = self::file(1, 'offer.pdf');
        $row = self::row(1);
        $single = $this->createMock(ProjectFileSorter::class);
        $single->expects(self::once())->method('decide')->willReturn(ProjectSortReply::parse('{"group":"Offers","summary":"Kitchen offer"}', []));
        $drops = $this->createMock(ProjectDropSorter::class);
        $drops->expects(self::never())->method('decide');
        $rows = $this->createStub(ProjectFileRepository::class);
        $rows->method('unplacedBy')->willReturn([$row]);

        $this->placer($single, $drops, $rows, [1 => $file])->place(self::project(), $file, $row, new User());

        self::assertSame('Offers', $row->getGroup());
    }

    public function testAFileOfAnotherAccountFolderOrNotReadStaysOutOfTheCall(): void
    {
        $file = self::file(1, 'offer.pdf');
        $row = self::row(1);
        $foreign = self::file(2, 'x.pdf')->setUserId(8);
        $otherFolder = self::file(3, 'y.pdf')->setGroupKey('project:other');
        $unread = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('jpg')->setFileName('z.jpg');
        $single = $this->createMock(ProjectFileSorter::class);
        $single->expects(self::once())->method('decide')->willReturn(ProjectSortReply::none());
        $drops = $this->createMock(ProjectDropSorter::class);
        $drops->expects(self::never())->method('decide');
        $rows = $this->createStub(ProjectFileRepository::class);
        $rows->method('unplacedBy')->willReturn([self::row(2), self::row(3), self::row(4)]);

        $this->placer($single, $drops, $rows, [1 => $file, 2 => $foreign, 3 => $otherFolder, 4 => $unread])->place(self::project(), $file, $row, new User());
    }

    public function testARowPlacedWhileItWaitedIsLeftAlone(): void
    {
        $row = self::row(1)->placeByPerson('Mine');
        $single = $this->createMock(ProjectFileSorter::class);
        $single->expects(self::never())->method('decide');
        $drops = $this->createMock(ProjectDropSorter::class);
        $drops->expects(self::never())->method('decide');

        $this->placer($single, $drops, $this->createStub(ProjectFileRepository::class), [])->place(self::project(), self::file(1, 'a.pdf'), $row, new User());

        self::assertSame('Mine', $row->getGroup());
    }

    public function testAGroupRenamedWhileTheCallRanIsNotBroughtBack(): void
    {
        $file = self::file(1, 'offer.pdf');
        $row = self::row(1);
        $single = $this->createStub(ProjectFileSorter::class);
        $single->method('decide')->willReturn(ProjectSortReply::parse('{"group":"Offers","summary":"Kitchen offer"}', ['Offers']));
        $rows = $this->createStub(ProjectFileRepository::class);
        $rows->method('groupsInProject')->willReturn(['Offers'], ['Quotes']);

        $this->placer($single, $this->createStub(ProjectDropSorter::class), $rows, [])->place(self::project(), $file, $row, new User());

        self::assertNull($row->getGroup(), 'the old name does not come back; the file stays unplaced');
    }

    public function testARowAPersonPlacedWhileTheCallRanKeepsTheirGroup(): void
    {
        $first = [self::file(1, 'offer.pdf'), self::row(1)];
        $second = [self::file(2, 'plan.pdf'), self::row(2)];
        $drops = $this->createStub(ProjectDropSorter::class);
        $drops->method('decide')->willReturnCallback(static function () use ($second): array {
            $second[1]->placeByPerson('Mine');

            return [
                ProjectSortReply::parse('{"group":"Offers","summary":"Kitchen offer"}', []),
                ProjectSortReply::parse('{"group":"Plans","summary":"Floor plan"}', []),
            ];
        });
        $rows = $this->createStub(ProjectFileRepository::class);
        $rows->method('unplacedBy')->willReturn([$first[1], $second[1]]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly(3))->method('refresh');

        $this->placer($this->createStub(ProjectFileSorter::class), $drops, $rows, [1 => $first[0], 2 => $second[0]], $em)
            ->place(self::project(), $first[0], $first[1], new User());

        self::assertSame('Offers', $first[1]->getGroup());
        self::assertSame('Mine', $second[1]->getGroup());
        self::assertNull($second[1]->getSummary());
        self::assertSame(ProjectFile::BY_PERSON, $second[1]->getGroupBy());
    }

    /**
     * @param array<int, File> $files
     */
    private function placer(ProjectFileSorter $single, ProjectDropSorter $drops, ProjectFileRepository $rows, array $files, ?EntityManagerInterface $em = null): ProjectFilePlacer
    {
        $repository = $this->createMock(FileRepository::class);
        $repository->expects(self::atMost(1))->method('findByUserAndIds')->willReturnCallback(
            static fn (int $userId, array $ids): array => array_values(array_filter(
                $files,
                static fn (File $file): bool => \in_array((int) $file->getId(), $ids, true),
            )),
        );

        return new ProjectFilePlacer($single, $drops, $rows, $repository, new LockFactory(new InMemoryStore()), $em ?? $this->createStub(EntityManagerInterface::class), $this->createStub(ProjectFileSight::class));
    }

    private static function project(): Project
    {
        $project = new Project(7, 'Flat', 'u-1', 'project:u-1');
        (new \ReflectionProperty(Project::class, 'id'))->setValue($project, 5);

        return $project;
    }

    private static function file(int $id, string $name): File
    {
        $file = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf')->setFileName($name)->setFileText('text of '.$name);
        $file->markVectorized();
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, $id);

        return $file;
    }

    private static function row(int $fileId): ProjectFile
    {
        return (new ProjectFile($fileId, 5, ProjectFile::ORIGIN_UPLOAD, 7))->setReadQueuedAt(time());
    }
}
