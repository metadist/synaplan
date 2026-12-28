<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\File;
use App\Entity\Project;
use App\Model\FolderFile;
use App\Repository\FolderFileQuery;
use App\Service\File\Mail\LeftOut;
use App\Service\File\Mail\MailText;
use App\Service\Project\File\MailHead;
use App\Service\Project\ProjectSourceService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The files of a folder without their texts, in parts: a folder holds any
 * number of files (§0 #219).
 */
final class FolderFileQueryTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private FolderFileQuery $query;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->query = new FolderFileQuery(static::getContainer()->get(Connection::class));
        $this->project = $this->newProject($this->newUser('folder-query'));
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

    public function testThePartsHoldEveryFileOnceTheNewestFirst(): void
    {
        $this->fill(FolderFileQuery::PART + 3);
        $all = $this->query->ids($this->project->getUserId(), $this->project->getGroupKey());

        $first = $this->part();
        $second = $this->part(end($first)->id);

        self::assertCount(FolderFileQuery::PART, $first);
        self::assertCount(3, $second);
        self::assertSame(array_reverse($all), array_column([...$first, ...$second], 'id'));
        self::assertSame([], $this->part(end($second)->id));
    }

    public function testAFolderShowsOnlyTheFilesOfItsOwner(): void
    {
        $mine = $this->newProjectFile($this->project, 'mine.txt');
        $this->newProjectFile($this->newProject($this->newUser('folder-query')), 'other-folder.txt');
        $foreign = new Project((int) $this->newUser('folder-query')->getId(), 'Copy', 'copy-uuid', $this->project->getGroupKey());
        $this->newProjectFile($foreign, 'other-owner.txt', withRow: false);

        self::assertSame([(int) $mine->getId()], array_column($this->part(), 'id'));
        self::assertSame([(int) $mine->getId() => 'mine.txt'], $this->query->names($this->project->getUserId(), $this->project->getGroupKey()));
        self::assertSame([(int) $mine->getId()], $this->query->ids($this->project->getUserId(), $this->project->getGroupKey()));
    }

    public function testAFileComesWithEverythingAListShowsButNotItsText(): void
    {
        $file = $this->newProjectFile($this->project, 'IMG_1.jpg', ProjectSourceService::SOURCE_LINK, 'https://example.com', 'jpg', 'A long description.');
        $file->setThumbPath('thumbs/1.webp');
        $this->em->flush();

        $listed = $this->part()[0];

        self::assertSame('', $listed->text);
        self::assertSame(
            [$file->getFileName(), 'jpg', $file->getStatus(), File::VECTOR_STATE_VECTORIZED, null, ProjectSourceService::SOURCE_LINK, 'https://example.com', $file->getFileSize(), $file->getCreatedAt(), $file->getUpdatedAt(), true, true],
            [$listed->name, $listed->type, $listed->state->status, $listed->state->vectorState, $listed->state->failure, $listed->origin->source, $listed->origin->sourceId, $listed->size, $listed->createdAt, $listed->updatedAt, $listed->hasThumb, $listed->isMedia()],
        );
    }

    public function testAFailedFileComesWithTheStartOfItsReason(): void
    {
        $failed = $this->newProjectFile($this->project, 'broken.pdf', type: 'pdf', text: str_repeat('ä', 2000));
        $failed->setStatus('error')->setVectorState(File::VECTOR_STATE_FAILED, 'unreadable');
        $this->em->flush();

        $listed = $this->part()[0];

        self::assertSame(str_repeat('ä', 500), $listed->text);
        self::assertSame('unreadable', $listed->state->failure);
    }

    public function testAMailComesWithItsHeadAndWhatWasLeftOutOfIt(): void
    {
        $body = "Hello,\n\nLeft out:\nnothing, really.\n\n".str_repeat('A long line. ', 500);
        $headers = [['From', 'a@example.com'], ['Date', '2026-12-28 09:00'], ['Subject', 'Offer']];
        $texts = [
            'with.eml' => MailText::render($headers, $body, ['plan.pdf'], [new LeftOut('film.mov', LeftOut::TOO_LARGE), new LeftOut('film.mov', LeftOut::TOO_LARGE)]),
            'without.eml' => MailText::render($headers, $body),
            'one-block.eml' => 'No headers here',
        ];
        foreach ($texts as $name => $text) {
            $this->newProjectFile($this->project, $name, type: 'eml', text: $text);
        }

        foreach ($this->part() as $listed) {
            self::assertLessThan(300, \strlen($listed->text), $listed->name);
            self::assertSame(MailHead::of('eml', $texts[$listed->name]), MailHead::of($listed->type, $listed->text), $listed->name);
        }
        self::assertSame(2, MailHead::of('eml', $this->part()[2]->text)['leftOut'][0]['count'] ?? null);
    }

    /**
     * @return list<FolderFile>
     */
    private function part(?int $before = null): array
    {
        return $this->query->part($this->project->getUserId(), $this->project->getGroupKey(), $before);
    }

    private function fill(int $files): void
    {
        $row = '(?, \'\', \'pdf\', \'a.pdf\', 1, \'application/pdf\', \'x\', ?, \'project_file\', \'extracted\', \'vectorized\', 1, 0, 0, 0, 0, 0, 1, 1)';
        foreach (array_chunk(range(1, $files), 200) as $part) {
            static::getContainer()->get(Connection::class)->executeStatement(
                'INSERT INTO BFILES (BUSERID, BFILEPATH, BFILETYPE, BFILENAME, BFILESIZE, BFILEMIME, BFILETEXT, BGROUPKEY, BSOURCE,
                                     BSTATUS, BVECTORSTATE, BCHUNKCOUNT, BKEEPSYNCED, BSTALE, BINCOMING, BEPHEMERAL, BGENERATED, BCREATEDAT, BUPDATEDAT)
                 VALUES '.implode(', ', array_fill(0, \count($part), $row)),
                array_merge(...array_fill(0, \count($part), [$this->project->getUserId(), $this->project->getGroupKey()])),
            );
        }
    }
}
