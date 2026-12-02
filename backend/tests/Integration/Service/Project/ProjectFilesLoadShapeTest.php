<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Service\Project\ProjectService;
use App\Service\Project\ProjectSourceService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * G31: the files list of a project makes at most six queries, whatever the
 * number of files. Measured on a project with 500 files, a tenth of them
 * mail attachments, some without their row.
 */
final class ProjectFilesLoadShapeTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const FILES = 500;
    private const MAX_QUERIES = 6;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testTheListOf500FilesMakesAtMostSixQueries(): void
    {
        $project = $this->newProject($this->newUser('project-load'));
        $this->fill($project);
        $this->em->clear();

        $holder = $this->debugData();
        $holder->reset();
        $sources = static::getContainer()->get(ProjectSourceService::class)->list(
            static::getContainer()->get(ProjectService::class)->get($project->getUuid(), $project->getUserId()),
        );
        $queries = \count($holder->getData()['default'] ?? []);

        self::assertCount(self::FILES, $sources);
        self::assertLessThanOrEqual(self::MAX_QUERIES, $queries, 'The files list must not query per file.');
    }

    private function fill(Project $project): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $now = time();
        $mailId = 0;
        for ($i = 0; $i < self::FILES; ++$i) {
            $isAttachment = 0 !== $mailId && 0 === $i % 10;
            $connection->insert('BFILES', [
                'BUSERID' => $project->getUserId(),
                'BFILEPATH' => '',
                'BFILETYPE' => 0 === $i % 50 ? 'eml' : 'pdf',
                'BFILENAME' => 'file-'.$i.'.pdf',
                'BFILESIZE' => 10,
                'BFILEMIME' => 'application/pdf',
                'BFILETEXT' => 0 === $i % 50 ? "From: a@example.com\nSubject: Offer {$i}\n\nBody" : 'Text '.$i,
                'BGROUPKEY' => $project->getGroupKey(),
                'BSOURCE' => $isAttachment ? 'mail_attachment' : 'project_file',
                'BSOURCEID' => $isAttachment ? (string) $mailId : null,
                'BSTATUS' => 'extracted',
                'BVECTORSTATE' => File::VECTOR_STATE_VECTORIZED,
                'BCHUNKCOUNT' => 1,
                'BKEEPSYNCED' => 0,
                'BSTALE' => 0,
                'BINCOMING' => 0,
                'BEPHEMERAL' => 0,
                'BGENERATED' => 0,
                'BCREATEDAT' => $now,
                'BUPDATEDAT' => $now,
            ]);
            $fileId = (int) $connection->lastInsertId();
            if (0 === $i % 50) {
                $mailId = $fileId;
            }
            if (0 !== $i % 7) {
                $connection->insert('BPROJECTFILES', [
                    'BFILEID' => $fileId,
                    'BPROJECTID' => $project->getId(),
                    'BGROUP' => 0 === $i % 3 ? 'Offers' : null,
                    'BGROUPBY' => ProjectFile::BY_AI,
                    'BORIGIN' => $isAttachment ? ProjectFile::ORIGIN_MAIL : ProjectFile::ORIGIN_UPLOAD,
                    'BPARENTFILEID' => $isAttachment ? $mailId : null,
                    'BVISIBILITY' => ProjectFile::VISIBILITY_PROJECT,
                    'BADDEDBY' => $project->getUserId(),
                    'BCREATED' => date('Y-m-d H:i:s'),
                ]);
            }
        }
    }

    private function debugData(): DebugDataHolder
    {
        $container = static::getContainer();
        self::assertTrue($container->has('doctrine.debug_data_holder'), 'The test kernel collects queries (doctrine profiling).');
        $holder = $container->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);

        return $holder;
    }
}
