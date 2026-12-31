<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Repository\ProjectFileRepository;
use App\Service\File\Mail\MailFileIntake;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What one part of the files list asks about its rows: the files' own, the
 * mails above an attachment, and how many attachments came with a mail.
 */
final class ProjectFileRepositoryTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private ProjectFileRepository $rows;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->rows = static::getContainer()->get(ProjectFileRepository::class);
        $this->project = $this->newProject($this->newUser('project-rows'));
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testOnlyTheRowsOfTheseFilesInThisProject(): void
    {
        $first = $this->mail();
        $this->mail();
        $elsewhere = (int) $this->newProjectFile($this->newProject($this->newUser('project-rows')), 'other.eml')->getId();

        self::assertSame([$first], array_keys($this->rows->byFiles($this->projectId(), [$first, $elsewhere])));
        self::assertSame([], $this->rows->byFiles($this->projectId(), []));
    }

    public function testEveryMailAboveAnAttachmentIsFound(): void
    {
        $outer = $this->mail();
        $middle = $this->mail($outer);
        $inner = $this->mail($middle);
        $this->mail();

        $found = array_keys($this->rows->mailsAndThoseAbove($this->projectId(), [$inner]));
        sort($found);

        self::assertSame([$outer, $middle, $inner], $found);
        self::assertSame([], $this->rows->mailsAndThoseAbove($this->projectId(), []));
    }

    public function testMailsThatNameEachOtherEndTheSearch(): void
    {
        $first = $this->mail();
        $second = $this->mail($first);
        $this->em->createQuery('UPDATE '.ProjectFile::class.' pf SET pf.parentFileId = :parent WHERE pf.fileId = :file')
            ->execute(['parent' => $second, 'file' => $first]);
        $this->em->clear();

        self::assertCount(2, $this->rows->mailsAndThoseAbove($this->projectId(), [$second]));
    }

    public function testAMailOfAnotherProjectIsNeverFound(): void
    {
        $foreign = (int) $this->newProjectFile($this->newProject($this->newUser('project-rows')), 'other.eml')->getId();
        $mine = $this->mail($foreign);

        self::assertSame([$mine], array_keys($this->rows->mailsAndThoseAbove($this->projectId(), [$mine, $foreign])));
    }

    public function testAttachmentsAreCountedWithAndWithoutTheirRow(): void
    {
        $mail = $this->mail();
        $other = $this->mail();
        $this->mail($mail);
        $this->newProjectFile($this->project, 'later.pdf', MailFileIntake::SOURCE, (string) $mail, withRow: false);
        $foreign = $this->newProject($this->newUser('project-rows'));
        $this->newProjectFile($foreign, 'foreign.pdf', MailFileIntake::SOURCE, (string) $mail, withRow: false);

        self::assertSame([$mail => 2], $this->counts([$mail, $other]));
        self::assertSame([], $this->counts([]));
    }

    public function testATextIsReadOnceForTheBoardWhateverTheFileIsCalled(): void
    {
        $row = $this->rows->findInProject($this->projectId(), $this->mail());
        self::assertInstanceOf(ProjectFile::class, $row);
        $row->finishBoardRead('hash-of-the-text');
        $this->em->flush();

        self::assertTrue($this->rows->wasReadForBoard($row, 'hash-of-the-text'));
        self::assertFalse($this->rows->wasReadForBoard($row, 'another-text'));
        self::assertFalse($this->rows->wasReadForBoard(new ProjectFile(1, $this->projectId() + 1, ProjectFile::ORIGIN_UPLOAD, $row->getAddedBy()), 'hash-of-the-text'));

        // What came of a private reading is there for its person alone, and not for a file everybody sees.
        $row->showTo(ProjectFile::VISIBILITY_PRIVATE);
        $this->em->flush();
        $same = new ProjectFile(1, $this->projectId(), ProjectFile::ORIGIN_CHAT, $row->getAddedBy());
        self::assertFalse($this->rows->wasReadForBoard($same, 'hash-of-the-text'));
        $same->showTo(ProjectFile::VISIBILITY_PRIVATE);
        self::assertTrue($this->rows->wasReadForBoard($same, 'hash-of-the-text'));
        $others = new ProjectFile(1, $this->projectId(), ProjectFile::ORIGIN_CHAT, $row->getAddedBy() + 1);
        $others->showTo(ProjectFile::VISIBILITY_PRIVATE);
        self::assertFalse($this->rows->wasReadForBoard($others, 'hash-of-the-text'));
    }

    /**
     * @param list<int> $mailIds
     *
     * @return array<int, int>
     */
    private function counts(array $mailIds): array
    {
        return $this->rows->attachmentCounts($this->projectId(), $this->project->getUserId(), $this->project->getGroupKey(), MailFileIntake::SOURCE, $mailIds);
    }

    private function mail(?int $in = null): int
    {
        $mail = null === $in
            ? $this->newProjectFile($this->project, 'mail.eml', type: 'eml')
            : $this->newProjectFile($this->project, 'inner.eml', MailFileIntake::SOURCE, (string) $in, 'eml');

        return (int) $mail->getId();
    }

    private function projectId(): int
    {
        return (int) $this->project->getId();
    }
}
