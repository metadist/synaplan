<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Message;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\User;
use App\Repository\ProjectBoardOpensRepository;
use App\Service\Project\Board\ProjectBoardStage;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Admin, Usage: the numbers of the project board are the sums of what was
 * done. Everything is compared with the numbers from before, because the
 * test database may hold other projects.
 */
final class AdminProjectBoardUsageTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ProjectFixturesTrait;

    private const URL = '/api/v1/admin/usage/project-board';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->admin = $this->newUser('board-usage-admin');
        $this->admin->setUserLevel('ADMIN');
        $this->em->flush();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testOnlyAnAdministratorReadsThem(): void
    {
        $this->client->request('GET', self::URL);
        self::assertResponseStatusCodeSame(401);

        $this->authenticateClient($this->client, $this->newUser('board-usage-member'));
        $this->client->request('GET', self::URL);
        self::assertResponseStatusCodeSame(403);
    }

    public function testChangesAndProposalsFollowThePeriod(): void
    {
        $before = $this->numbers('7d');
        $all = $this->numbers('all');
        $project = $this->newProject($this->newUser());
        $this->item($project, [[ProjectItemLog::ACTION_CREATED, ProjectBoardStage::WRITTEN, 7], [ProjectItemLog::ACTION_UNDONE, ProjectBoardStage::WRITTEN, 7]]);
        $this->item($project, [[ProjectItemLog::ACTION_CREATED, ProjectBoardStage::TO_CONFIRM, null], [ProjectItemLog::ACTION_ACCEPTED, null, null]]);
        $old = $this->item($project, [[ProjectItemLog::ACTION_CREATED, ProjectBoardStage::WRITTEN, 5]]);
        $this->em->getConnection()->executeStatement(
            'UPDATE BPROJECTITEMLOG SET BCREATED = ? WHERE BITEMID = ?',
            [gmdate('Y-m-d H:i:s', time() - 8 * 86400), $old],
        );

        $after = $this->numbers('7d');
        self::assertSame($before['changes']['written'] + 1, $after['changes']['written']);
        self::assertSame($before['changes']['undone'] + 1, $after['changes']['undone']);
        self::assertSame($before['proposals']['accepted'] + 1, $after['proposals']['accepted']);
        self::assertSame($all['changes']['written'] + 2, $this->numbers('all')['changes']['written']);
        self::assertSame(['undoneBelow' => 10, 'acceptedAbove' => 60], $after['goals']);
    }

    public function testOpeningsAreCountedPerProjectAndDay(): void
    {
        $before = $this->numbers('7d')['opens'];
        $week = $this->newProject($this->newUser());
        $this->open($week, 0);
        $this->open($week, 0);
        $this->open($week, 2);
        $this->open($this->newProject($this->newUser()), 9);

        self::assertSame(['times' => $before['times'] + 3, 'projects' => $before['projects'] + 1], $this->numbers('7d')['opens']);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BPROJECTBOARDOPENS WHERE BPROJECTID = ?', [$week->getId()]));
    }

    public function testTheThirdWeekOfAProjectIsToldApartByItsBoard(): void
    {
        // Counting began with the first opening on record: well before these projects.
        $this->open($this->newProject($this->newUser()), 60);
        $before = $this->numbers('all')['thirdWeek'];

        $used = $this->projectOfAge(30);
        $this->open($used, 25);
        $this->message($used, 30 - 15, 'IN');

        $left = $this->projectOfAge(30);
        $this->open($left, 29);
        $this->message($left, 30 - 13, 'IN');
        $this->message($left, 30 - 22, 'IN');
        $this->message($left, 30 - 15, 'OUT');

        // Its board was opened in the third week only: that is no project "with board".
        $late = $this->projectOfAge(30);
        $this->open($late, 30 - 16);
        $this->message($late, 30 - 20, 'IN');

        // Too young to have had a whole third week.
        $this->open($this->projectOfAge(20), 19);

        $after = $this->numbers('all')['thirdWeek'];
        self::assertSame(['projects' => $before['withBoard']['projects'] + 2, 'used' => $before['withBoard']['used'] + 1], $after['withBoard']);
        self::assertSame(['projects' => $before['withoutBoard']['projects'] + 1, 'used' => $before['withoutBoard']['used'] + 1], $after['withoutBoard']);
    }

    /**
     * @param list<array{0: string, 1: int|null, 2: int|null}> $rows action, stage, message
     */
    private function item(Project $project, array $rows): int
    {
        $userId = $project->getUserId();
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN, 'Measure', ProjectItem::SOURCE_MESSAGE, $userId);
        $this->em->persist($item);
        $this->em->flush();
        foreach ($rows as [$action, $stage, $message]) {
            $row = new ProjectItemLog((int) $project->getId(), (int) $item->getId(), $action, null, $userId, $stage);
            $row->setMessageId($message);
            $this->em->persist($row);
            $this->em->flush();
        }

        return (int) $item->getId();
    }

    private function open(Project $project, int $daysAgo): void
    {
        static::getContainer()->get(ProjectBoardOpensRepository::class)->record((int) $project->getId(), new \DateTimeImmutable('-'.$daysAgo.' days'));
    }

    private function projectOfAge(int $days): Project
    {
        $project = $this->newProject($this->newUser());
        $this->em->getConnection()->executeStatement('UPDATE BPROJECTS SET BCREATED = ? WHERE BID = ?', [gmdate('Y-m-d H:i:s', time() - $days * 86400), $project->getId()]);

        return $project;
    }

    private function message(Project $project, int $daysAgo, string $direction): void
    {
        $owner = $this->em->find(User::class, $project->getUserId());
        \assert($owner instanceof User);
        $chat = $this->newChat($owner, $project);
        $message = new Message();
        $message->setUserId($project->getUserId());
        $message->setChat($chat);
        $message->setTrackingId(1);
        $message->setProviderIndex('WEB');
        $message->setUnixTimestamp(time() - $daysAgo * 86400);
        $message->setDateTime(gmdate('YmdHis', time() - $daysAgo * 86400));
        $message->setMessageType('WEB');
        $message->setFile(0);
        $message->setTopic('CHAT');
        $message->setLanguage('en');
        $message->setText('Hello');
        $message->setDirection($direction);
        $message->setStatus('complete');
        $this->em->persist($message);
        $this->em->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function numbers(string $period): array
    {
        $this->authenticateClient($this->client, $this->admin);
        $this->client->request('GET', self::URL.'?period='.$period);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
