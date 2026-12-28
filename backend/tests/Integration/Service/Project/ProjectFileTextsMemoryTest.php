<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Service\File\FileGroupDeletionService;
use App\Service\Project\ProjectSourceService;
use App\Service\Project\Search\ProjectSearch;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A project holds any number of files (§0 #219), and the text of one file
 * can be megabytes. So nothing may hold the texts of a whole project at
 * once: not the files list, not "Read now", not the search, not an upload,
 * and not the deletion. Measured on 100 files with half a megabyte of text
 * each; all of them together would take more than 50 MB.
 */
final class ProjectFileTextsMemoryTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const FILES = 100;
    private const TEXT_BYTES = 512 * 1024;
    private const LIST_MAX_BYTES = 8 * 1024 * 1024;
    /** The deletion loads whole files, but only a few of them at a time. */
    private const DELETE_MAX_BYTES = 36 * 1024 * 1024;

    private EntityManagerInterface $em;
    private User $owner;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->owner = $this->newUser('project-texts');
        $this->project = $this->newProject($this->owner);
        $this->fill();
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

    public function testTheFilesListLoadsNoTexts(): void
    {
        $sources = static::getContainer()->get(ProjectSourceService::class);
        $listed = [];

        $grew = $this->memoryOf(function () use ($sources, &$listed): void {
            $listed = $sources->list($this->project);
        });

        self::assertCount(self::FILES, $listed);
        self::assertLessThan(self::LIST_MAX_BYTES, $grew);
    }

    public function testReadNowForEveryFileLoadsNoTexts(): void
    {
        $photo = $this->newProjectFile($this->project, 'IMG_0001.jpg', type: 'jpg', text: '');
        $photo->setStatus('uploaded')->setVectorState(File::VECTOR_STATE_NONE);
        $this->em->flush();
        $sources = static::getContainer()->get(ProjectSourceService::class);
        $queued = 0;

        $grew = $this->memoryOf(function () use ($sources, &$queued): void {
            $queued = $sources->readAll($this->project, $this->owner);
        });

        self::assertSame(1, $queued);
        self::assertLessThan(self::LIST_MAX_BYTES, $grew);
    }

    public function testTheSearchLoadsNoTexts(): void
    {
        $search = static::getContainer()->get(ProjectSearch::class);
        $found = [];

        $grew = $this->memoryOf(function () use ($search, &$found): void {
            $found = $search->search($this->project, $this->owner, 'file-42');
        });

        self::assertSame('file-42.pdf', implode('', array_column($found['files'][0]['name'], 'text')));
        self::assertLessThan(self::LIST_MAX_BYTES, $grew);
    }

    public function testDeletingTheFolderHoldsOnlyAFewTextsAtATime(): void
    {
        $deletion = static::getContainer()->get(FileGroupDeletionService::class);
        $result = [];

        $grew = $this->memoryOf(function () use ($deletion, &$result): void {
            $result = $deletion->deleteGroup((int) $this->owner->getId(), $this->project->getGroupKey());
        });

        self::assertSame(self::FILES, $result['deletedFiles']);
        self::assertSame(0, $this->rowsIn('BFILES', 'BGROUPKEY', $this->project->getGroupKey()));
        self::assertSame(0, $this->rowsIn('BPROJECTFILES', 'BPROJECTID', $this->project->getId()));
        self::assertLessThan(self::DELETE_MAX_BYTES, $grew);
    }

    /** How much more memory than before the call needed at its highest point, in bytes. */
    private function memoryOf(callable $call): int
    {
        $this->em->clear();
        $this->project = $this->em->find(Project::class, $this->project->getId()) ?? throw new \LogicException('The project is gone.');
        $this->owner = $this->em->find(User::class, $this->owner->getId()) ?? throw new \LogicException('The account is gone.');
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $call();

        return memory_get_peak_usage() - $before;
    }

    private function rowsIn(string $table, string $column, int|string|null $value): int
    {
        return (int) static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE '.$column.' = ?', [$value]);
    }

    /** The texts are made in the database, so writing them costs this process nothing. */
    private function fill(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        for ($i = 0; $i < self::FILES; ++$i) {
            $connection->executeStatement(
                'INSERT INTO BFILES (BUSERID, BFILEPATH, BFILETYPE, BFILENAME, BFILESIZE, BFILEMIME, BFILETEXT, BGROUPKEY, BSOURCE,
                                     BSTATUS, BVECTORSTATE, BCHUNKCOUNT, BKEEPSYNCED, BSTALE, BINCOMING, BEPHEMERAL, BGENERATED, BCREATEDAT, BUPDATEDAT)
                 VALUES (:user, \'\', \'pdf\', :name, 10, \'application/pdf\', REPEAT(\'x\', :bytes), :folder, :source,
                         \'extracted\', :state, 1, 0, 0, 0, 0, 0, :now, :now)',
                [
                    'user' => $this->owner->getId(),
                    'name' => 'file-'.$i.'.pdf',
                    'bytes' => self::TEXT_BYTES,
                    'folder' => $this->project->getGroupKey(),
                    'source' => ProjectSourceService::SOURCE_FILE,
                    'state' => File::VECTOR_STATE_VECTORIZED,
                    'now' => time(),
                ],
            );
            $connection->insert('BPROJECTFILES', [
                'BFILEID' => $connection->lastInsertId(),
                'BPROJECTID' => $this->project->getId(),
                'BGROUPBY' => ProjectFile::BY_AI,
                'BORIGIN' => ProjectFile::ORIGIN_UPLOAD,
                'BVISIBILITY' => ProjectFile::VISIBILITY_PROJECT,
                'BADDEDBY' => $this->owner->getId(),
                'BCREATED' => date('Y-m-d H:i:s'),
            ]);
        }
    }
}
