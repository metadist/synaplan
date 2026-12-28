<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\User;
use App\Repository\ProjectItemLogRepository;
use App\Service\Project\Item\ProjectItemAnswers;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * "Add all", "Reject all" and their undo (PJ43): every proposal sent is
 * answered in one call, and nothing that does not wait, belongs to another
 * project or is another member's private item is touched.
 */
final class ProjectItemAnswersTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ProjectFixturesTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    public function testAllProposalsAreAddedAndWaitAgainAfterUndo(): void
    {
        $project = $this->project($user = $this->signIn());
        $new = $this->item($project, $user);
        $late = $this->item($project, $user, ProjectItem::STATE_OPEN, ['dueAt' => '2027-01-05']);

        $answer = $this->answer($project, [$new, $late], 'accept');
        self::assertSame(0, $answer['kept']);
        self::assertSame(['open', 'open'], array_column($answer['items'], 'state'));
        self::assertSame([null, '2027-01-05'], array_column($answer['items'], 'dueAt'));
        self::assertSame([null, null], array_column($answer['items'], 'proposedChange'));

        $back = $this->answer($project, [$new, $late], 'undo');
        self::assertSame(['proposed', 'open'], array_column($back['items'], 'state'));
        self::assertSame([null, null], array_column($back['items'], 'dueAt'));
        self::assertSame([null, ['dueAt' => '2027-01-05']], array_column($back['items'], 'proposedChange'));
        self::assertSame([ProjectItemLog::ACTION_ACCEPTED, ProjectItemLog::ACTION_UNDONE], $this->actions($new));

        self::assertSame(2, $this->answer($project, [$new, $late], 'undo')['kept'], 'a second undo changes nothing');
    }

    public function testAllProposalsAreRejectedAndWaitAgainAfterUndo(): void
    {
        $project = $this->project($user = $this->signIn());
        $new = $this->item($project, $user);
        $late = $this->item($project, $user, ProjectItem::STATE_OPEN, ['state' => 'done']);

        $answer = $this->answer($project, [$new, $late], 'reject');
        self::assertSame(['dropped', 'open'], array_column($answer['items'], 'state'), 'the item a change waited on stays');
        self::assertSame([null, null], array_column($answer['items'], 'proposedChange'));

        $back = $this->answer($project, [$new, $late], 'undo');
        self::assertSame(['proposed', 'open'], array_column($back['items'], 'state'));
        self::assertSame(['state' => 'done'], $back['items'][1]['proposedChange']);
    }

    public function testWhatDoesNotWaitIsLeftAloneAndCounted(): void
    {
        $project = $this->project($user = $this->signIn());
        $waits = $this->item($project, $user);
        $open = $this->item($project, $user, ProjectItem::STATE_OPEN);
        $gone = $this->item($project, $user, ProjectItem::STATE_DROPPED);
        $breaksRule = $this->item($project, $user, ProjectItem::STATE_OPEN, ['amount' => '12.00']);

        $answer = $this->answer($project, [$open, $breaksRule, $waits, $gone, $waits], 'accept');

        self::assertSame([$waits->getUuid()], array_column($answer['items'], 'id'));
        self::assertSame(3, $answer['kept']);
        self::assertSame(['amount' => '12.00'], $this->fresh($breaksRule)->getProposedChange()['fields'] ?? null);
        self::assertSame(ProjectItem::STATE_DROPPED, $this->fresh($gone)->getState());
    }

    public function testUndoKeepsWhatThePersonChangedSince(): void
    {
        $project = $this->project($user = $this->signIn());
        $item = $this->item($project, $user);
        $this->answer($project, [$item], 'accept');
        $this->send('PATCH', $project, '/'.$item->getUuid(), ['title' => 'Mine now']);

        $back = $this->answer($project, [$item], 'undo');

        self::assertSame([[], 1], [$back['items'], $back['kept']]);
        self::assertSame('Mine now', $this->fresh($item)->getTitle());
    }

    /** The row of the page answers with PATCH, and its Undo takes that answer back. */
    #[TestWith([ProjectItem::STATE_OPEN])]
    #[TestWith([ProjectItem::STATE_DONE])]
    public function testUndoAfterAYesToARemovalBringsBackTheStateAndTheProposal(string $state): void
    {
        $project = $this->project($user = $this->signIn());
        $item = $this->item($project, $user, $state, ['state' => 'dropped']);
        $this->send('PATCH', $project, '/'.$item->getUuid(), ['proposedChange' => 'accept']);
        self::assertSame(ProjectItem::STATE_DROPPED, $this->fresh($item)->getState());

        $back = $this->answer($project, [$item], 'undo');

        self::assertSame([$state, ['state' => 'dropped'], 0], [$back['items'][0]['state'], $back['items'][0]['proposedChange'], $back['kept']]);
    }

    public function testUndoMovesTheTasksOfADateBack(): void
    {
        $project = $this->project($user = $this->signIn());
        $date = $this->item($project, $user, ProjectItem::STATE_OPEN, ['startAt' => '2027-01-08'], ProjectItem::KIND_DATE);
        $date->setStartAt(new \DateTimeImmutable('2027-01-05', new \DateTimeZone('UTC')));
        $task = $this->item($project, $user, ProjectItem::STATE_OPEN);
        $task->setParentId($date->getId());
        $task->setEndAt(new \DateTimeImmutable('2027-01-04', new \DateTimeZone('UTC')));
        $this->em->flush();

        $this->answer($project, [$date], 'accept');
        self::assertSame('2027-01-07', $this->fresh($task)->getEndAt()->format('Y-m-d'));
        $this->answer($project, [$date], 'undo');
        self::assertSame('2027-01-04', $this->fresh($task)->getEndAt()->format('Y-m-d'));
    }

    public function testADateAndItsTasksAreAnsweredTogetherWhateverTheirOrder(): void
    {
        $project = $this->project($user = $this->signIn());
        $early = $this->item($project, $user);
        $date = $this->item($project, $user, ProjectItem::STATE_OPEN, ['startAt' => '2027-01-08'], ProjectItem::KIND_DATE);
        $date->setStartAt(new \DateTimeImmutable('2027-01-05', new \DateTimeZone('UTC')));
        $late = $this->item($project, $user);
        $breaksRule = $this->item($project, $user, ProjectItem::STATE_OPEN, ['amount' => '12.00']);
        foreach ([$early, $late, $breaksRule] as $task) {
            $task->setParentId($date->getId());
            $task->setEndAt(new \DateTimeImmutable('2027-01-04', new \DateTimeZone('UTC')));
        }
        $this->em->flush();

        $answer = $this->answer($project, [$early, $date, $late, $breaksRule], 'accept');

        self::assertSame(1, $answer['kept']);
        foreach ([$early, $late, $breaksRule] as $task) {
            self::assertSame('2027-01-07', $this->fresh($task)->getEndAt()->format('Y-m-d'), 'every task moved with its date');
            self::assertSame(ProjectItem::STATE_OPEN, $this->fresh($task)->getState());
        }
        self::assertNotNull($this->fresh($breaksRule)->getProposedChange());
        self::assertSame([ProjectItemLog::ACTION_ACCEPTED, ProjectItemLog::ACTION_UPDATED], $this->actions($early));
        self::assertSame([ProjectItemLog::ACTION_UPDATED, ProjectItemLog::ACTION_ACCEPTED], $this->actions($late));
    }

    /** One flush per item compared every item with every other: thousands of proposals took minutes. */
    public function testThousandsOfProposalsAreStoredInOneGo(): void
    {
        $project = $this->project($user = $this->signIn());
        $ids = $this->newProjectItems($project, array_fill(0, 3000, ['BSTATE' => ProjectItem::STATE_PROPOSED]));
        $uuids = $this->em->getConnection()->fetchFirstColumn('SELECT BUUID FROM BPROJECTITEMS WHERE BPROJECTID = ?', [$project->getId()]);
        self::assertCount(3000, $ids);
        $flushes = 0;
        static::getContainer()->get('doctrine')->getManager()->getEventManager()->addEventListener('onFlush', new class($flushes) {
            public function __construct(private int &$flushes)
            {
            }

            public function onFlush(): void
            {
                ++$this->flushes;
            }
        });

        $answers = static::getContainer()->get(ProjectItemAnswers::class);
        foreach (['accept' => ProjectItem::STATE_OPEN, 'undo' => ProjectItem::STATE_PROPOSED] as $answer => $state) {
            $flushes = 0;
            $result = $answers->answer($project, (int) $user->getId(), ['items' => $uuids, 'answer' => $answer]);

            self::assertSame([3000, 0], [\count($result['items']), $result['kept']]);
            self::assertSame(1, $flushes);
            self::assertSame(3000, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BPROJECTITEMS WHERE BPROJECTID = ? AND BSTATE = ?', [$project->getId(), $state]));
        }
    }

    public function testAnotherProjectsAndAnotherMembersItemsAreNeverAnswered(): void
    {
        $user = $this->signIn();
        $stranger = $this->user();
        $project = $this->project($user);
        $mine = $this->item($this->project($user), $user);
        $foreign = $this->item($this->project($stranger), $stranger);
        $private = $this->item($project, $stranger);
        $private->setVisibility(ProjectItem::VISIBILITY_PRIVATE);
        $this->em->flush();

        foreach (['accept', 'reject', 'undo'] as $answer) {
            $result = $this->answer($project, [$mine, $foreign, $private], $answer);
            self::assertSame([[], 3], [$result['items'], $result['kept']]);
        }
        foreach ([$mine, $foreign, $private] as $item) {
            self::assertSame(ProjectItem::STATE_PROPOSED, $this->fresh($item)->getState());
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function unreadable(): iterable
    {
        yield 'no items' => [['items' => [], 'answer' => 'accept']];
        yield 'items missing' => [['answer' => 'accept']];
        yield 'not a list of ids' => [['items' => [['x']], 'answer' => 'accept']];
        yield 'unknown answer' => [['items' => ['x'], 'answer' => 'maybe']];
        yield 'no answer' => [['items' => ['x']]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('unreadable')]
    public function testARequestThatSaysNothingIsRefused(array $body): void
    {
        $project = $this->project($this->signIn());

        $this->send('POST', $project, '/answer', $body);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @param list<ProjectItem> $items
     *
     * @return array{items: list<array<string, mixed>>, kept: int}
     */
    private function answer(Project $project, array $items, string $answer): array
    {
        $this->send('POST', $project, '/answer', ['items' => array_map(static fn (ProjectItem $item): string => $item->getUuid(), $items), 'answer' => $answer]);
        $content = (string) $this->client->getResponse()->getContent();
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), $content);
        /** @var array{items: list<array<string, mixed>>, kept: int} $data */
        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);

        return $data;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(string $method, Project $project, string $rest, array $body): void
    {
        $this->client->request($method, '/api/v1/projects/'.$project->getUuid().'/items'.$rest, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<string>
     */
    private function actions(ProjectItem $item): array
    {
        return array_map(static fn (ProjectItemLog $row): string => $row->getAction(), static::getContainer()->get(ProjectItemLogRepository::class)->forItem((int) $item->getId()));
    }

    private function fresh(ProjectItem $item): ProjectItem
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $found = $em->find(ProjectItem::class, $item->getId());
        self::assertInstanceOf(ProjectItem::class, $found);

        return $found;
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    /**
     * @param array<string, mixed>|null $change
     */
    private function item(Project $project, User $author, string $state = ProjectItem::STATE_PROPOSED, ?array $change = null, string $kind = ProjectItem::KIND_TASK): ProjectItem
    {
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), $kind, $state, 'From the offer', ProjectItem::SOURCE_FILE, (int) $author->getId());
        $item->setAllDay(true);
        if (null !== $change) {
            $item->setProposedChange(['fields' => $change, 'stage' => 2, 'messageId' => 4711]);
        }
        $this->em->persist($item);
        $this->em->flush();

        return $item;
    }

    private function signIn(): User
    {
        $user = $this->user();
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    private function user(): User
    {
        $user = (new User())
            ->setMail('project-items-'.uniqid().'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('project-items-'.uniqid())
            ->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function project(User $owner, ?string $zone = 'UTC'): Project
    {
        $uuid = Uuid::v4()->toRfc4122();
        $project = new Project((int) $owner->getId(), 'Kitchen', $uuid, 'project:'.$uuid);
        $project->setTimezone($zone);
        $this->em->persist($project);
        $this->em->flush();

        return $project;
    }
}
