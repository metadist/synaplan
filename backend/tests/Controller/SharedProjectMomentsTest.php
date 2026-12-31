<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\StreamController;
use App\Entity\Chat;
use App\Entity\Project;
use App\Entity\Share;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ShareRepository;
use App\Service\Iam\AccessGate;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\KnowledgeFolderKind;
use App\Service\Project\ProjectChatMembership;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\Sharing\ProjectChatHandOver;
use App\Service\Project\Sharing\ProjectChatSharing;
use App\Service\Project\Sharing\ProjectDepartures;
use App\Service\Project\Sharing\ProjectMembers;
use App\Service\RAG\RagScopeResolver;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Two things that happen to a shared project in the same moment, and what
 * asking about many projects costs. Another request is played by a statement
 * past the entity manager: what this one has read is old from then on.
 */
final class SharedProjectMomentsTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $ana;
    private User $ben;
    private Project $project;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->beginTransaction();
        // The switches as they are stored, not from the environment: reading one is a question to the database too.
        $config = static::getContainer()->get(ConfigRepository::class);
        foreach ([ProjectsConfig::ENABLED, ProjectsConfig::BOARD_ENABLED, ProjectsConfig::CALENDAR_FEED_ENABLED, ProjectsConfig::EXPORT_ENABLED] as $switch) {
            $config->setValue(0, ProjectsConfig::GROUP, $switch, '1');
        }
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig($config));
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->project = $this->newProject($this->ana);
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

    /** A double click on "Invite": the second request looked before the first one had stored its row. */
    public function testTwoInvitationsOfOnePersonInTheSameMomentAreOne(): void
    {
        $row = ['BRESOURCEKIND' => ProjectMembers::KIND, 'BRESOURCEID' => $this->project->getUuid(), 'BSUBJECTTYPE' => Share::SUBJECT_USER, 'BSUBJECTID' => (int) $this->ben->getId(), 'BPERMISSION' => Permission::Edit->value, 'BGRANTEDBY' => (int) $this->ana->getId(), 'BCREATED' => time()];
        $other = new class($this->em, $row) {
            public bool $isDone = false;

            /** @param array<string, int|string> $row */
            public function __construct(private readonly EntityManagerInterface $em, private readonly array $row)
            {
            }

            public function preFlush(): void
            {
                if (!$this->isDone) {
                    $this->isDone = true;
                    $this->em->getConnection()->insert('BSHARES', $this->row);
                }
            }
        };
        $this->em->flush();
        // The project is closed for the first invitation, and that is written before the share is.
        $this->em->getEventManager()->addEventListener(Events::preFlush, $other);

        $this->shareProject($this->project, $this->ana, $this->ben);

        self::assertTrue($other->isDone);
        self::assertCount(1, static::getContainer()->get(ShareRepository::class)->findForResource(ProjectMembers::KIND, $this->project->getUuid()));
    }

    public function testAnAnswerThatEndsAfterItsPersonLeftIsStoredWithTheChat(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $chat = $this->sharedChatOfBen();
        $this->scriptTheModel(fn () => $this->shareProject($this->project, $this->ana, $this->ben, false));

        // The frames go into the response instead of the test's output.
        (new \ReflectionProperty(StreamController::class, 'sseCaptureMode'))->setValue(static::getContainer()->get(StreamController::class), true);
        $this->authenticateClient($this->client, $this->ben);
        $this->client->request('POST', '/api/v1/messages/stream', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(
            ['message' => '@AI how wide is it?', 'chatId' => $chat->getId(), 'trackId' => random_int(1, 1_000_000_000)],
            \JSON_THROW_ON_ERROR,
        ));
        self::assertResponseIsSuccessful();

        $rows = $this->em->getConnection()->fetchAllNumeric('SELECT BDIRECT, BUSERID, BAUTHORID FROM BMESSAGES WHERE BCHATID = ? ORDER BY BID', [$chat->getId()]);
        $of = [(int) $this->ana->getId(), (int) $this->ben->getId()];
        self::assertSame([['IN', ...$of], ['OUT', ...$of]], array_map(static fn (array $row): array => [$row[0], (int) $row[1], (int) $row[2]], $rows));
    }

    public function testAChatSharedInTheMeantimeIsPrivateInTheProjectItMovesTo(): void
    {
        $garden = $this->newProject($this->ana, 'Garden');
        $this->shareProject($garden, $this->ana, $this->ben);
        $chat = $this->newChat($this->ana, $this->project);
        $this->elsewhere('UPDATE BCHATS SET BPROJECTSHARED = 1 WHERE BID = ?', $chat);

        static::getContainer()->get(ProjectChatMembership::class)->move($chat, $garden->getUuid());

        self::assertSame([(int) $garden->getId(), 0], $this->placeOf($chat));
    }

    public function testAChatThatPassedToTheOwnerInTheMeantimeStaysInTheProject(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $chat = $this->sharedChatOfBen();
        $other = $this->sharedChatOfBen();
        foreach ([$chat, $other] as $passed) {
            $this->elsewhere('UPDATE BCHATS SET BUSERID = '.(int) $this->ana->getId().' WHERE BID = ?', $passed);
        }

        foreach ([
            fn () => static::getContainer()->get(ProjectChatMembership::class)->move($chat, null),
            fn () => static::getContainer()->get(ProjectChatSharing::class)->takeBack($this->project, $other),
        ] as $late) {
            try {
                $late();
                self::fail('Ben changed a chat that is not his any more.');
            } catch (ProjectException $e) {
                self::assertSame(ProjectException::NOT_FOUND, $e->getCode());
            }
        }

        self::assertSame([(int) $this->project->getId(), 1], $this->placeOf($chat));
        self::assertSame([(int) $this->project->getId(), 1], $this->placeOf($other));
    }

    public function testAChatThatMovedAwayInTheMeantimeIsNotHandedOver(): void
    {
        $bens = $this->newProject($this->ben, 'Boat');
        $chat = $this->sharedChatOfBen();
        $handOver = static::getContainer()->get(ProjectChatHandOver::class);
        $move = new class((int) $chat->getId(), (int) $bens->getId()) {
            public bool $isDone = false;

            public function __construct(private readonly int $chatId, private readonly int $projectId)
            {
            }

            public function postLoad(PostLoadEventArgs $event): void
            {
                if (!$this->isDone && $event->getObject() instanceof Chat && $event->getObject()->getId() === $this->chatId) {
                    $this->isDone = true;
                    $event->getObjectManager()->getConnection()->executeStatement('UPDATE BCHATS SET BPROJECTID = ? WHERE BID = ?', [$this->projectId, $this->chatId]);
                }
            }
        };
        // It is found in the project, and moved before it is its turn.
        $this->em->clear();
        $this->em->getEventManager()->addEventListener(Events::postLoad, $move);

        self::assertSame([], $handOver->settle((int) $this->project->getId(), (int) $this->ben->getId(), (int) $this->ana->getId()));
        self::assertTrue($move->isDone);
        self::assertSame((int) $bens->getId(), $this->placeOf($chat)[0]);
        self::assertSame((int) $this->ben->getId(), (int) $this->em->getConnection()->fetchOne('SELECT BUSERID FROM BCHATS WHERE BID = ?', [$chat->getId()]));
    }

    /** The deletion of an account can still fail after its chats have passed on; then its person has the chat again. */
    public function testThePreviewPictureOfAPassedChatWaitsForTheCommitOfTheAccount(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $picture = 'passed-chat-'.bin2hex(random_bytes(4)).'.png';
        $stored = static::getContainer()->getParameter('app.upload_dir').'/'.$picture;
        (new Filesystem())->dumpFile($stored, 'data');
        $chat = $this->sharedChatOfBen()->setOgImagePath($picture);
        $this->em->flush();

        try {
            $afterTheCommit = static::getContainer()->get(ProjectDepartures::class)->erase((int) $this->ben->getId());
            self::assertSame((int) $this->ana->getId(), $chat->getUserId());
            self::assertNull($chat->getOgImagePath());
            self::assertFileExists($stored);

            $afterTheCommit();
            self::assertFileDoesNotExist($stored);
        } finally {
            (new Filesystem())->remove($stored);
        }
    }

    /** An account without a name is called by its mail address elsewhere. */
    public function testNobodyReadsTheMailAddressOfTheOthers(): void
    {
        $this->ana->setUserDetails([]);
        $this->ben->setUserDetails([]);
        $this->em->flush();
        $this->shareProject($this->project, $this->ana, $this->ben);
        $chat = $this->sharedChatOfBen();

        foreach ([$this->ana, $this->ben] as $reader) {
            foreach (['', '/'.$this->project->getUuid(), '/'.$this->project->getUuid().'/members', '/'.$this->project->getUuid().'/chats'] as $path) {
                $this->authenticateClient($this->client, $reader);
                $this->client->request('GET', '/api/v1/projects'.$path);
                self::assertResponseIsSuccessful();
                self::assertStringNotContainsString('@', (string) $this->client->getResponse()->getContent(), $path);
            }
        }
        self::assertNotNull($chat->getId());
    }

    public function testTheListAsksTheSameNumberOfQuestionsHoweverManyProjectsThereAre(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $few = [$this->selectsOfTheList($this->ana), $this->selectsOfTheList($this->ben)];
        for ($i = 0; $i < 8; ++$i) {
            $this->shareProject($this->newProject($this->ana, 'Room '.$i), $this->ana, $this->ben);
        }
        $this->newProject($this->ana, 'Alone');

        self::assertSame($few, [$this->selectsOfTheList($this->ana), $this->selectsOfTheList($this->ben)]);
        self::assertSame(['Alone'], array_column(array_filter($this->list($this->ana), static fn (array $project): bool => !$project['shared']), 'name'));
        self::assertCount(9, $this->list($this->ben));
    }

    public function testTheFolderOfAProjectIsNoFolderOfItsOwn(): void
    {
        $this->newProjectFile($this->project, 'plan.txt');
        $folder = KnowledgeFolderKind::resourceId((int) $this->ana->getId(), $this->project->getGroupKey());
        $this->authenticateClient($this->client, $this->ana);
        $this->client->request('POST', '/api/v1/shares', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(
            ['kind' => KnowledgeFolderKind::KEY, 'resource' => $folder, 'subjectType' => 'user', 'subjectId' => $this->ben->getId(), 'permission' => 'use'],
            \JSON_THROW_ON_ERROR,
        ));
        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());

        $this->em->persist((new Share())->setResourceKind(KnowledgeFolderKind::KEY)->setResourceId($folder)->setSubjectType(Share::SUBJECT_USER)
            ->setSubjectId((int) $this->ben->getId())->setPermission(Permission::Use->value)->setGrantedBy((int) $this->ana->getId()));
        $this->em->flush();
        self::assertNull(static::getContainer()->get(AccessGate::class)->highestGranted($this->ben, KnowledgeFolderKind::KEY, $folder));
        self::assertFalse(static::getContainer()->get(RagScopeResolver::class)->canUse((int) $this->ben->getId(), (int) $this->ana->getId(), $this->project->getGroupKey()));
    }

    private function sharedChatOfBen(): Chat
    {
        $chat = $this->newChat($this->ben, $this->project);
        $chat->shareWithProject(true);
        $this->em->flush();

        return $chat;
    }

    private function elsewhere(string $sql, Chat $chat): void
    {
        self::assertSame(1, (int) $this->em->getConnection()->executeStatement($sql, [$chat->getId()]));
    }

    /** @return array{0: int, 1: int} its project, and whether it is shared there */
    private function placeOf(Chat $chat): array
    {
        $row = $this->em->getConnection()->fetchNumeric('SELECT BPROJECTID, BPROJECTSHARED FROM BCHATS WHERE BID = ?', [$chat->getId()]);
        self::assertIsArray($row);

        return [(int) $row[0], (int) $row[1]];
    }

    private function selectsOfTheList(User $reader): int
    {
        $count = fn (): int => (int) $this->em->getConnection()->fetchNumeric("SHOW SESSION STATUS LIKE 'Com_select'")[1];
        $this->list($reader);
        $before = $count();
        $this->list($reader);

        return $count() - $before;
    }

    /** @return list<array<string, mixed>> */
    private function list(User $reader): array
    {
        $this->authenticateClient($this->client, $reader);
        $this->client->request('GET', '/api/v1/projects');
        self::assertResponseIsSuccessful();

        return ((array) json_decode((string) $this->client->getResponse()->getContent(), true))['projects'];
    }
}
