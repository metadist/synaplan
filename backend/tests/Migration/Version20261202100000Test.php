<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Entity\ProjectFile;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\ProjectSourceService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261202100000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * BPROJECTFILES (PJ50): the migration gives every source that already
 * exists its row, with its origin from BFILES.BSOURCE and a mail
 * attachment's mail, and running it twice changes nothing. The table is
 * already in the test schema; its CREATE TABLE is left out here because it
 * commits on its own in MariaDB and would end the test's transaction.
 */
final class Version20261202100000Test extends KernelTestCase
{
    use ProjectFixturesTrait;

    private Connection $connection;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testEveryExistingSourceGetsItsRowOnceWithItsOrigin(): void
    {
        $user = $this->newUser('project-migration');
        $project = $this->newProject($user);
        $other = $this->newProject($this->newUser('project-migration'));
        $upload = $this->newProjectFile($project, 'offer.pdf', withRow: false);
        $link = $this->newProjectFile($project, 'https://example.com', ProjectSourceService::SOURCE_LINK, 'https://example.com', withRow: false);
        $text = $this->newProjectFile($project, 'Note', ProjectSourceService::SOURCE_TEXT, withRow: false);
        $mail = $this->newProjectFile($project, 'a.eml', type: 'eml', withRow: false);
        $attachment = $this->newProjectFile($project, 'plan.pdf', MailFileIntake::SOURCE, (string) $mail->getId(), withRow: false);
        $foreign = $this->newProjectFile($other, 'foreign.pdf', withRow: false);
        $this->connection->executeStatement('UPDATE BFILES SET BGROUPKEY = ? WHERE BID = ?', [$project->getGroupKey(), $foreign->getId()]);

        $this->runMigration();
        $first = $this->rows((int) $project->getId());
        $this->runMigration();

        self::assertSame($first, $this->rows((int) $project->getId()));
        self::assertSame([
            $upload->getId() => [ProjectFile::ORIGIN_UPLOAD, null, ProjectFile::BY_AI, null],
            $link->getId() => [ProjectFile::ORIGIN_LINK, null, ProjectFile::BY_AI, null],
            $text->getId() => [ProjectFile::ORIGIN_TEXT, null, ProjectFile::BY_AI, null],
            $mail->getId() => [ProjectFile::ORIGIN_UPLOAD, null, ProjectFile::BY_AI, null],
            $attachment->getId() => [ProjectFile::ORIGIN_MAIL, $mail->getId(), ProjectFile::BY_AI, null],
        ], $first, 'A file of another account in a folder of the same name never joins the project.');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BPROJECTFILES WHERE BPROJECTID = ?', [$other->getId()]));
    }

    public function testARowThatExistsIsLeftAsItIs(): void
    {
        $project = $this->newProject($this->newUser('project-migration'));
        $file = $this->newProjectFile($project, 'offer.pdf');
        $this->connection->executeStatement("UPDATE BPROJECTFILES SET BGROUP = 'Offers', BGROUPBY = 'person' WHERE BFILEID = ?", [$file->getId()]);

        $this->runMigration();

        self::assertSame([$file->getId() => [ProjectFile::ORIGIN_UPLOAD, null, ProjectFile::BY_PERSON, 'Offers']], $this->rows((int) $project->getId()));
    }

    /**
     * @return array<int, array{0: string, 1: ?int, 2: string, 3: ?string}>
     */
    private function rows(int $projectId): array
    {
        $out = [];
        foreach ($this->connection->fetchAllAssociative('SELECT BFILEID, BORIGIN, BPARENTFILEID, BGROUPBY, BGROUP FROM BPROJECTFILES WHERE BPROJECTID = ? ORDER BY BFILEID', [$projectId]) as $row) {
            $out[(int) $row['BFILEID']] = [
                (string) $row['BORIGIN'],
                null === $row['BPARENTFILEID'] ? null : (int) $row['BPARENTFILEID'],
                (string) $row['BGROUPBY'],
                null === $row['BGROUP'] ? null : (string) $row['BGROUP'],
            ];
        }

        return $out;
    }

    private function runMigration(): void
    {
        require_once \dirname(__DIR__, 2).'/migrations/Version20261202100000.php';
        $migration = new Version20261202100000($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            if (str_starts_with(ltrim($query->getStatement()), 'CREATE TABLE')) {
                continue;
            }
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }
}
