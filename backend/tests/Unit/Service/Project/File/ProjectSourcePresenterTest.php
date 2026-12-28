<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Model\FolderFile;
use App\Model\FolderFileOrigin;
use App\Model\FolderFileState;
use App\Repository\FolderFileQuery;
use App\Repository\ProjectFileRepository;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\File\ProjectSourcePresenter;
use App\Service\Project\ProjectSource;
use PHPUnit\Framework\TestCase;

/**
 * The list keeps asking while a file still waits for its group. An
 * attachment waits for its mail: it is not sorted on its own, it follows
 * the mail into the group the sorter gives the mail.
 */
final class ProjectSourcePresenterTest extends TestCase
{
    private const MAIL = 41;
    private const ATTACHMENT = 42;
    private const INNER = 43;
    private const INNER_ATTACHMENT = 44;

    public function testAnAttachmentIsSortingWhileItsMailWaitsForTheSorter(): void
    {
        $mailRow = $this->row(self::MAIL)->setReadQueuedAt(time());

        $attachment = $this->listed([$mailRow, $this->row(self::ATTACHMENT, self::MAIL)])[self::ATTACHMENT];

        self::assertTrue($attachment->place->sorting);
    }

    public function testAnAttachmentWithoutARowYetIsSortingWhileItsMailWaits(): void
    {
        $mailRow = $this->row(self::MAIL)->setReadQueuedAt(time());

        $attachment = $this->listed([$mailRow], [self::ATTACHMENT => self::MAIL])[self::ATTACHMENT];

        self::assertNull($attachment->place->group);
        self::assertTrue($attachment->place->sorting);
    }

    public function testAnAttachmentIsSortingWhileItsMailIsPlacedButNotPassedOnYet(): void
    {
        $mailRow = $this->row(self::MAIL)->setReadQueuedAt(time())->sortByAi('Loans', 'An offer.');

        $listed = $this->listed([$mailRow, $this->row(self::ATTACHMENT, self::MAIL)]);

        self::assertFalse($listed[self::MAIL]->place->sorting);
        self::assertTrue($listed[self::ATTACHMENT]->place->sorting);
    }

    public function testAnAttachmentInAMailInsideAMailWaitsForTheOuterMail(): void
    {
        $rows = [
            $this->row(self::MAIL)->setReadQueuedAt(time()),
            $this->row(self::INNER, self::MAIL),
            $this->row(self::INNER_ATTACHMENT, self::INNER),
        ];

        self::assertTrue($this->listed($rows)[self::INNER_ATTACHMENT]->place->sorting);
    }

    public function testAnAttachmentInAMailInsideAMailWaitsWhileTheInnerMailHasNotPassedItsGroupOn(): void
    {
        $rows = [
            $this->row(self::MAIL)->sortByAi('Loans', 'An offer.'),
            $this->row(self::INNER, self::MAIL)->setReadQueuedAt(time())->sortByAi('Loans', null),
        ];

        $listed = $this->listed($rows, [self::INNER_ATTACHMENT => self::INNER]);

        self::assertFalse($listed[self::INNER]->place->sorting);
        self::assertTrue($listed[self::INNER_ATTACHMENT]->place->sorting);
    }

    public function testAnAttachmentStopsSortingOnceItHasTheMailsGroup(): void
    {
        $mailRow = $this->row(self::MAIL)->setReadQueuedAt(time())->sortByAi('Loans', 'An offer.');
        $attachmentRow = $this->row(self::ATTACHMENT, self::MAIL)->sortByAi('Loans', null);

        self::assertFalse($this->listed([$mailRow, $attachmentRow])[self::ATTACHMENT]->place->sorting);
    }

    public function testAnAttachmentOfAMailThatIsDoneDoesNotKeepTheListAsking(): void
    {
        $mailRow = $this->row(self::MAIL)->sortByAi('Loans', 'An offer.');

        self::assertFalse($this->listed([$mailRow, $this->row(self::ATTACHMENT, self::MAIL)])[self::ATTACHMENT]->place->sorting);
    }

    public function testAnAttachmentAPersonLeftWithoutAGroupIsNotSorting(): void
    {
        $mailRow = $this->row(self::MAIL)->setReadQueuedAt(time());
        $attachmentRow = $this->row(self::ATTACHMENT, self::MAIL)->placeByPerson(null);

        self::assertFalse($this->listed([$mailRow, $attachmentRow])[self::ATTACHMENT]->place->sorting);
    }

    public function testAnAttachmentOfAMailWhoseSorterNeverAnsweredStopsAsking(): void
    {
        $mailRow = $this->row(self::MAIL)->setReadQueuedAt(time() - ProjectSourcePresenter::SORT_STALE_SECONDS - 1);

        self::assertFalse($this->listed([$mailRow, $this->row(self::ATTACHMENT, self::MAIL)])[self::ATTACHMENT]->place->sorting);
    }

    public function testMailsThatPointAtEachOtherDoNotHangTheList(): void
    {
        $rows = [$this->row(self::MAIL, self::INNER), $this->row(self::INNER, self::MAIL)];

        self::assertFalse($this->listed($rows)[self::MAIL]->place->sorting);
    }

    public function testAnAttachmentWaitsForAMailThatIsInAnotherPartOfTheList(): void
    {
        $outer = $this->row(self::MAIL)->setReadQueuedAt(time());
        $rows = $this->createMock(ProjectFileRepository::class);
        $rows->method('byFiles')->willReturn([]);
        $rows->expects(self::once())->method('mailsAndThoseAbove')->with(self::anything(), [self::INNER])
            ->willReturn([self::INNER => $this->row(self::INNER, self::MAIL), self::MAIL => $outer]);
        $folder = $this->createStub(FolderFileQuery::class);
        $folder->method('part')->willReturn([$this->file(self::INNER_ATTACHMENT, self::INNER)]);

        $listed = (new ProjectSourcePresenter($folder, $rows))->list(new Project(7, 'Kitchen', 'u-1', 'project:u-1'));

        self::assertTrue($listed[0]->place->sorting);
    }

    /**
     * @param list<ProjectFile> $rows
     * @param array<int, int>   $withoutRow attachments that have no row yet, with the ID of their mail
     *
     * @return array<int, ProjectSource>
     */
    private function listed(array $rows, array $withoutRow = []): array
    {
        $byFile = [];
        $files = [];
        foreach ($rows as $row) {
            $byFile[$row->getFileId()] = $row;
            $files[] = $this->file($row->getFileId(), $row->getParentFileId());
        }
        foreach ($withoutRow as $id => $mail) {
            $files[] = $this->file($id, $mail);
        }
        $folder = $this->createStub(FolderFileQuery::class);
        $folder->method('part')->willReturn($files);
        $rowRepository = $this->createStub(ProjectFileRepository::class);
        $rowRepository->method('byFiles')->willReturn($byFile);

        $out = [];
        foreach ((new ProjectSourcePresenter($folder, $rowRepository))->list(new Project(7, 'Kitchen', 'u-1', 'project:u-1')) as $source) {
            $out[$source->id] = $source;
        }

        return $out;
    }

    private function row(int $fileId, ?int $parent = null): ProjectFile
    {
        return new ProjectFile($fileId, 1, null === $parent ? ProjectFile::ORIGIN_UPLOAD : ProjectFile::ORIGIN_MAIL, 7, $parent);
    }

    private function file(int $id, ?int $parent): FolderFile
    {
        return new FolderFile(
            $id,
            $id.'.eml',
            'eml',
            new FolderFileState('uploaded', File::VECTOR_STATE_VECTORIZED),
            null === $parent ? new FolderFileOrigin('web_upload') : new FolderFileOrigin(MailFileIntake::SOURCE, (string) $parent),
            10,
            1,
            1,
            false,
        );
    }
}
