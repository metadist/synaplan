<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\User;
use App\Repository\ProjectBoardOpensRepository;
use App\Repository\ProjectMemberFeedRepository;
use App\Service\File\FileStorageService;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Iam\Erasure\ProjectEraser;
use App\Service\Iam\UserDeletionService;
use App\Service\Project\Calendar\ProjectFeedToken;
use App\Service\Project\ProjectService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * G29, fail closed: every table whose name starts with `BPROJECT` is named
 * by the project eraser, and a full project (files on disk with index
 * entries, a mail with attachments, items with their log) leaves nothing
 * behind, neither when the project is deleted nor with the account.
 */
final class ProjectErasureCoverageTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = static::getContainer()->get(Connection::class);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testEveryProjectTableIsNamedByTheEraser(): void
    {
        $tables = array_values(array_filter(
            $this->db->createSchemaManager()->listTableNames(),
            static fn (string $table): bool => str_starts_with(strtoupper($table), 'BPROJECT'),
        ));
        $named = array_map(
            fn (string $class): string => strtoupper($this->em->getClassMetadata($class)->getTableName()),
            ProjectEraser::covers(),
        );

        self::assertNotEmpty($tables);
        self::assertSame([], array_values(array_diff(array_map('strtoupper', $tables), $named)), 'A BPROJECT table is not erased. Name its entity in ProjectEraser::covers() and delete its rows there.');
    }

    public function testDeletingAFullProjectLeavesNothing(): void
    {
        $user = $this->newUser('project-erase');
        $project = $this->fullProject($user);
        [$projectId, $folder, $paths, $fileIds] = $this->footprint($project);

        static::getContainer()->get(ProjectService::class)->delete($project, ProjectService::CHATS_DELETE);

        $this->assertNothingLeft($projectId, (int) $user->getId(), $folder, $paths, $fileIds);
    }

    public function testDeletingTheAccountLeavesNothing(): void
    {
        $user = $this->newUser('project-erase');
        $project = $this->fullProject($user);
        [$projectId, $folder, $paths, $fileIds] = $this->footprint($project);
        $userId = (int) $user->getId();

        static::getContainer()->get(UserDeletionService::class)->deleteUser($user);

        $this->assertNothingLeft($projectId, $userId, $folder, $paths, $fileIds);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM BPROJECTS WHERE BUSERID = ?', [$userId]));
    }

    private function fullProject(User $user): Project
    {
        $project = $this->newProject($user);
        $storage = static::getContainer()->get(FileStorageService::class);

        $offer = $this->newProjectFile($project, 'offer.txt');
        $mail = $this->newProjectFile($project, 'Offer.eml', type: 'eml', text: "From: a@example.com\nSubject: Offer\n\nHello");
        $this->newProjectFile($project, 'plan.pdf', MailFileIntake::SOURCE, (string) $mail->getId());
        $this->newProjectFile($project, 'photo.jpg', MailFileIntake::SOURCE, (string) $mail->getId(), withRow: false);
        foreach ([$offer, $mail] as $file) {
            $stored = $storage->storeRawContent('Bytes of '.$file->getFileName(), (int) $user->getId(), $file->getFileName(), 'text/plain');
            self::assertTrue($stored['success']);
            $file->setFilePath((string) $stored['path']);
            $this->vector($project, $file);
        }
        $this->newChat($user, $project);

        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN, 'Measure', ProjectItem::SOURCE_MESSAGE, (int) $user->getId());
        $this->em->persist($item);
        $this->em->flush();
        $this->em->persist(new ProjectItemLog((int) $project->getId(), (int) $item->getId(), ProjectItemLog::ACTION_CREATED, null, (int) $user->getId()));
        $this->em->flush();
        static::getContainer()->get(ProjectBoardOpensRepository::class)->record((int) $project->getId(), new \DateTimeImmutable());
        static::getContainer()->get(ProjectMemberFeedRepository::class)->put((int) $project->getId(), (int) $user->getId(), ProjectFeedToken::hash(ProjectFeedToken::create()), '', null, new \DateTimeImmutable(), true);

        return $project;
    }

    private function vector(Project $project, File $file): void
    {
        $this->db->executeStatement(
            'INSERT INTO BRAG (BUID, BMID, BGROUPKEY, BTYPE, BSTART, BEND, BTEXT, BEMBED, BCREATED)
             VALUES (:uid, :mid, :gkey, 0, 1, 2, :text, VEC_FromText(:vec), :created)',
            [
                'uid' => $project->getUserId(),
                'mid' => $file->getId(),
                'gkey' => $project->getGroupKey(),
                'text' => 'chunk',
                'vec' => '['.implode(',', array_fill(0, 1024, 0.1)).']',
                'created' => time(),
            ],
        );
    }

    /**
     * @return array{0: int, 1: string, 2: list<string>, 3: list<int>}
     */
    private function footprint(Project $project): array
    {
        $storage = static::getContainer()->get(FileStorageService::class);
        $files = $this->db->fetchAllAssociative('SELECT BID, BFILEPATH FROM BFILES WHERE BUSERID = ? AND BGROUPKEY = ?', [$project->getUserId(), $project->getGroupKey()]);
        $paths = [];
        foreach ($files as $row) {
            if ('' !== (string) $row['BFILEPATH']) {
                $path = $storage->getAbsolutePath((string) $row['BFILEPATH']);
                self::assertFileExists($path);
                $paths[] = $path;
            }
        }
        self::assertCount(2, $paths);
        self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM BPROJECTFILES WHERE BPROJECTID = ?', [$project->getId()]));

        return [(int) $project->getId(), $project->getGroupKey(), $paths, array_map(static fn (array $r): int => (int) $r['BID'], $files)];
    }

    /**
     * @param list<string> $paths
     * @param list<int>    $fileIds
     */
    private function assertNothingLeft(int $projectId, int $userId, string $folder, array $paths, array $fileIds): void
    {
        foreach (['BPROJECTFILES', 'BPROJECTITEMS', 'BPROJECTITEMLOG', 'BPROJECTBRIEFS', 'BPROJECTBOARDOPENS'] as $table) {
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE BPROJECTID = ?', [$projectId]), $table);
        }
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM BPROJECTS WHERE BID = ?', [$projectId]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM BFILES WHERE BUSERID = ? AND BGROUPKEY = ?', [$userId, $folder]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM BCHATS WHERE BPROJECTID = ?', [$projectId]));
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM BRAG WHERE BUID = ? AND (BGROUPKEY = ? OR BMID IN (?))',
            [$userId, $folder, $fileIds],
            [ParameterType::INTEGER, ParameterType::STRING, ArrayParameterType::INTEGER],
        ));
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
    }
}
