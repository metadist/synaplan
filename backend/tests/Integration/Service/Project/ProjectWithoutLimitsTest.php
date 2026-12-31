<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Board\ProjectBoardFileWriter;
use App\Service\Project\Board\ProjectBoardOp;
use App\Service\Project\Board\ProjectBoardWriter;
use App\Service\Project\Board\ProjectPlanWriter;
use App\Service\Project\File\ProjectFileIntake;
use App\Service\Project\File\ProjectFileRows;
use App\Service\Project\Item\ProjectItemService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * A project holds any number of items and files (§0 #219). It stands here
 * where the limits of 1,000 items and 500 files used to be, and still takes
 * more on every way in.
 */
final class ProjectWithoutLimitsTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const ITEMS = 1000;
    private const FILES = 500;

    private EntityManagerInterface $em;
    private User $owner;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->owner = $this->newUser('project-no-limits');
        $this->project = $this->newProject($this->owner);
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

    public function testAnItemMoreIsTakenByHandFromAChatFromAPlanAndFromAFile(): void
    {
        $this->fillItems();
        $userId = (int) $this->owner->getId();
        $zone = new \DateTimeZone('Europe/Berlin');
        $container = static::getContainer();

        $container->get(ProjectItemService::class)->createAll($this->project, $userId, [
            ['kind' => 'task', 'title' => 'Typed by hand'],
            ['kind' => 'task', 'title' => 'Typed with it'],
        ]);
        $said = $container->get(ProjectBoardWriter::class)->write($this->project, $userId, 'Said in the chat', 9001, 9002, [
            new ProjectBoardOp(ProjectBoardOp::ADD, ProjectItem::KIND_TASK, null, ProjectBoardOp::SAID_STATED, ProjectBoardOp::FROM_MESSAGE, 'Said in the chat', ['title' => 'Said in the chat']),
        ], []);
        $plan = $container->get(ProjectPlanWriter::class)->write($this->project, $userId, 9003, 9004, 1, [['kind' => 'task', 'title' => 'Step of a plan']], $zone);
        $file = $this->newProjectFile($this->project, 'offer.pdf');
        $read = $container->get(ProjectBoardFileWriter::class)->propose($this->project, $userId, (int) $file->getId(), [
            new ProjectBoardOp(ProjectBoardOp::ADD, ProjectItem::KIND_TASK, null, ProjectBoardOp::SAID_DERIVED, ProjectBoardOp::FROM_FILE, '', ['title' => 'Found in a file']),
        ], 0, $zone);

        self::assertCount(1, $said);
        self::assertSame([], $plan['skipped']);
        self::assertCount(1, $read);
        self::assertTrue($container->get(ProjectBoardFileWriter::class)->hasRoom((int) $this->project->getId()));
        self::assertSame(self::ITEMS + 5, $container->get(ProjectItemRepository::class)->countOnBoard((int) $this->project->getId()));
    }

    public function testAFileMoreIsTakenByAnUploadAndFromAChat(): void
    {
        $this->fillFiles();
        $container = static::getContainer();

        $container->get(ProjectFileRows::class)->assertRoom($this->project, 20);
        $chat = $this->newChat($this->owner, $this->project);
        $attached = $this->attachment();

        self::assertTrue($container->get(ProjectFileIntake::class)->attached($attached, $chat, $this->message($chat, $attached)));
        self::assertSame(self::FILES + 1, $container->get(ProjectFileRepository::class)->countFilesInFolder([(int) $this->owner->getId()], $this->project->getGroupKey()));
    }

    private function fillItems(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        for ($i = 0; $i < self::ITEMS; ++$i) {
            $connection->insert('BPROJECTITEMS', [
                'BUUID' => Uuid::v4()->toRfc4122(),
                'BPROJECTID' => $this->project->getId(),
                'BKIND' => ProjectItem::KIND_TASK,
                'BSTATE' => ProjectItem::STATE_OPEN,
                'BVISIBILITY' => ProjectItem::VISIBILITY_PROJECT,
                'BTITLE' => 'Task '.$i,
                'BSOURCEKIND' => ProjectItem::SOURCE_MANUAL,
                'BALLDAY' => 0,
                'BESTIMATED' => 0,
                'BCREATEDBY' => $this->owner->getId(),
                'BCREATED' => '2026-12-01 09:00:00',
                'BUPDATED' => '2026-12-01 09:00:00',
            ]);
        }
    }

    private function fillFiles(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        for ($i = 0; $i < self::FILES; ++$i) {
            $connection->insert('BFILES', [
                'BUSERID' => $this->owner->getId(),
                'BFILEPATH' => '',
                'BFILETYPE' => 'pdf',
                'BFILENAME' => 'file-'.$i.'.pdf',
                'BFILESIZE' => 10,
                'BFILEMIME' => 'application/pdf',
                'BFILETEXT' => 'Text '.$i,
                'BGROUPKEY' => $this->project->getGroupKey(),
                'BSOURCE' => 'project_file',
                'BSTATUS' => 'extracted',
                'BVECTORSTATE' => File::VECTOR_STATE_VECTORIZED,
                'BCHUNKCOUNT' => 1,
                'BKEEPSYNCED' => 0,
                'BSTALE' => 0,
                'BINCOMING' => 0,
                'BEPHEMERAL' => 0,
                'BGENERATED' => 0,
                'BCREATEDAT' => time(),
                'BUPDATEDAT' => time(),
            ]);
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

    private function attachment(): File
    {
        $file = (new File())
            ->setUserId((int) $this->owner->getId())
            ->setFilePath('')
            ->setFileType('pdf')
            ->setFileName('one-more.pdf')
            ->setFileSize(10)
            ->setFileMime('application/pdf')
            ->setFileText('Offer for the kitchen')
            ->setSource('chat_attachment')
            ->setStatus('extracted');
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }

    private function message(Chat $chat, File $file): Message
    {
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setText('Here is the offer')
            ->setDirection('IN')
            ->setTrackingId(time())
            ->setProviderIndex('WEB')
            ->setTopic('CHAT')
            ->setDateTime(date('YmdHis'))
            ->setUnixTimestamp(time());
        $message->addFile($file);
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }
}
