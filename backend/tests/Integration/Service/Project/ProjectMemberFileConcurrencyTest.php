<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Project;
use App\Entity\User;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\File\ProjectSourceRemoval;
use App\Service\Project\ProjectException;
use App\Tests\Trait\ProjectFixturesTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A member leaves in the moment their file is added. A second connection
 * plays the end of the membership and commits for real, so these tests
 * commit too and clean up after.
 */
#[SkipDatabaseRollback]
final class ProjectMemberFileConcurrencyTest extends KernelTestCase
{
    use ProjectFixturesTrait;
    use SharedChatFixturesTrait;

    private EntityManagerInterface $em;
    private Connection $connection;
    private Connection $other;
    private bool $isDone = false;
    private User $ana;
    private User $ben;
    private Project $project;
    /** @var list<array<string, mixed>> */
    private array $settings;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->other = DriverManager::getConnection($this->connection->getParams());
        $this->other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->settings = $this->connection->fetchAllAssociative("SELECT * FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP IN ('IAM', 'PROJECTS')");
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->project = $this->newProject($this->ana);
        $this->shareProject($this->project, $this->ana, $this->ben);
    }

    protected function tearDown(): void
    {
        $this->other->close();
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->connection->delete('BPROJECTFILES', ['BPROJECTID' => (int) $this->project->getId()]);
        $this->connection->delete('BSHARES', ['BRESOURCEKIND' => 'project', 'BRESOURCEID' => $this->project->getUuid()]);
        $this->connection->delete('BPROJECTS', ['BID' => (int) $this->project->getId()]);
        foreach ([$this->ana, $this->ben] as $user) {
            $this->connection->delete('BFILES', ['BUSERID' => (int) $user->getId()]);
            $this->connection->delete('BUSER', ['BID' => (int) $user->getId()]);
        }
        $this->connection->executeStatement("DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP IN ('IAM', 'PROJECTS')");
        foreach ($this->settings as $row) {
            $this->connection->insert('BCONFIG', $row);
        }
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testAFileWhosePersonLeftAMomentBeforeItsRowStaysInTheirLibrary(): void
    {
        $file = $this->newProjectFile($this->project, 'tiles.txt', withRow: false, by: $this->ben);
        $this->before('/^SELECT .* FROM BPROJECTS .*FOR UPDATE/s', function () use ($file): void {
            $this->other->delete('BSHARES', ['BRESOURCEKIND' => 'project', 'BRESOURCEID' => $this->project->getUuid()]);
            $this->other->update('BFILES', ['BGROUPKEY' => null], ['BID' => (int) $file->getId()]);
        });

        try {
            static::getContainer()->get(ProjectFileRows::class)->record($this->project, $file, (int) $this->ben->getId());
            self::fail('The file has no place in the project any more.');
        } catch (ProjectException $e) {
            self::assertSame(404, $e->getCode());
        }

        self::assertTrue($this->isDone);
        self::assertSame(0, $this->rows());
        self::assertSame([(int) $this->ben->getId(), null], array_values((array) $this->connection->fetchAssociative('SELECT BUSERID, BGROUPKEY FROM BFILES WHERE BID = ?', [$file->getId()])));
    }

    public function testTheEndOfAMembershipWaitsForAFileThatIsJustAdded(): void
    {
        $file = $this->newProjectFile($this->project, 'tiles.txt', withRow: false, by: $this->ben);
        $hadToWait = false;
        $this->before('/^INSERT INTO BPROJECTFILES/', function () use (&$hadToWait): void {
            try {
                $this->other->fetchOne('SELECT BID FROM BPROJECTS WHERE BID = ? FOR UPDATE', [$this->project->getId()]);
            } catch (LockWaitTimeoutException) {
                $hadToWait = true;
            }
        });

        static::getContainer()->get(ProjectFileRows::class)->record($this->project, $file, (int) $this->ben->getId());

        self::assertTrue($this->isDone);
        self::assertTrue($hadToWait);
        self::assertSame(1, $this->rows());

        $this->shareProject($this->project, $this->ana, $this->ben, false);
        self::assertSame(0, $this->rows());
    }

    /** The owner removes a file while its person deletes it: both are done, nobody gets an error. */
    public function testRemovingAFileThatIsDeletedInTheSameMomentEndsQuietly(): void
    {
        $file = $this->newProjectFile($this->project, 'tiles.txt', by: $this->ben);
        $fileId = (int) $file->getId();
        $this->before('/^DELETE FROM BPROJECTFILES/', function () use ($fileId): void {
            $this->other->delete('BFILES', ['BID' => $fileId]);
        });

        static::getContainer()->get(ProjectSourceRemoval::class)->remove($this->project, $fileId, (int) $this->ana->getId());

        self::assertTrue($this->isDone);
        self::assertSame(0, $this->rows());
    }

    private function rows(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BPROJECTFILES WHERE BPROJECTID = ?', [$this->project->getId()]);
    }

    /** Runs once, right before the first such statement is sent. */
    private function before(string $statement, \Closure $run): void
    {
        $logger = static::getContainer()->get('monolog.logger.doctrine');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler(new class(function () use ($run): void {
            if (!$this->isDone) {
                $this->isDone = true;
                $run();
            }
        }, $statement) extends AbstractHandler {
            public function __construct(private readonly \Closure $run, private readonly string $statement)
            {
                parent::__construct(Level::Debug);
            }

            public function handle(LogRecord $record): bool
            {
                $sql = $record->context['sql'] ?? null;
                if (\is_string($sql) && 1 === preg_match($this->statement, $sql)) {
                    ($this->run)();
                }

                return false;
            }
        });
    }
}
