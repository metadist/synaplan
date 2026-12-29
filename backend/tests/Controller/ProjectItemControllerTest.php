<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectItemList;
use App\Service\Project\ProjectsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * The project board's items through the API (PJ30): each kind is created,
 * changed, finished and dropped by hand; every change is logged; an item is
 * only reachable inside its own project and only by those who may see it.
 */
final class ProjectItemControllerTest extends WebTestCase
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

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testWithoutASignInNothingIsRead(): void
    {
        $this->client->request('GET', '/api/v1/projects/'.Uuid::v4()->toRfc4122().'/items');

        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->httpStatus());
    }

    public function testWithTheBoardOffEveryRouteAnswersNotConfigured(): void
    {
        $user = $this->signIn();
        $project = $this->project($user);
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig(static::getContainer()->get(ConfigRepository::class), '1', '0'));

        $this->send('POST', $project, '', ['kind' => 'task', 'title' => 'Measure']);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
        self::assertSame('feature_not_configured', $this->json()['error'] ?? null);
    }

    public function testTheProjectListSaysTheBoardIsOnForTheCaller(): void
    {
        $this->signIn();

        $this->client->request('GET', '/api/v1/projects');

        self::assertTrue($this->json()['board'] ?? null);
    }

    public function testTheProjectListSaysTheBoardIsOffForAMemberWhenOnlyAdminsHaveIt(): void
    {
        $this->signIn();
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig(static::getContainer()->get(ConfigRepository::class), '1', 'admins'));

        $this->client->request('GET', '/api/v1/projects');

        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertFalse($this->json()['board'] ?? null, 'so the app asks the board nothing');
    }

    public function testEachKindIsCreatedOpenAndShapedForItsKind(): void
    {
        $project = $this->project($this->signIn());

        $task = $this->create($project, ['kind' => 'task', 'title' => 'Measure the niche', 'dueAt' => '2026-12-02', 'contact' => 'Mr Vogt']);
        $date = $this->create($project, ['kind' => 'date', 'title' => 'Measuring', 'startAt' => '2026-11-30T10:00:00Z', 'rrule' => 'freq=weekly;byday=mo']);
        $decision = $this->create($project, ['kind' => 'decision', 'title' => 'Steinwerk worktop', 'detail' => 'Cheaper and in stock']);
        $cost = $this->create($project, ['kind' => 'cost', 'title' => 'Deposit', 'amount' => 8400, 'estimated' => false]);
        $note = $this->create($project, ['kind' => 'note', 'title' => 'The niche is 560 x 590 mm']);

        self::assertSame(['open', 'open', 'open', 'open', 'open'], array_column([$task, $date, $decision, $cost, $note], 'state'));
        self::assertSame('2026-12-02', $task['dueAt']);
        self::assertTrue($task['allDay']);
        self::assertNull($task['startAt']);
        self::assertSame('2026-11-30T10:00:00+00:00', $date['startAt']);
        self::assertSame('FREQ=WEEKLY;BYDAY=MO', $date['rrule']);
        self::assertSame('8400.00', $cost['amount']);
        self::assertSame('manual', $note['sourceKind']);
        self::assertSame('project', $note['visibility']);
    }

    public function testATimeWithoutZoneIsReadInTheProjectZoneAcrossDst(): void
    {
        $project = $this->project($this->signIn(), 'Europe/Berlin');

        $winter = $this->create($project, ['kind' => 'date', 'title' => 'Winter', 'startAt' => '2026-11-30T10:00']);
        $summer = $this->create($project, ['kind' => 'date', 'title' => 'Summer', 'startAt' => '2027-07-01T10:00']);

        self::assertSame('2026-11-30T09:00:00+00:00', $winter['startAt']);
        self::assertSame('2027-07-01T08:00:00+00:00', $summer['startAt']);
    }

    public function testAnItemNamesTheChatItWasSaidInOnlyWhileThatChatIsTheReadersAndInTheProject(): void
    {
        $user = $this->signIn();
        $project = $this->project($user);
        $chat = $this->chat($user, $project, 'Offers');
        $note = $this->stored($project, $user, 'note', 'open');
        $note->setSourceId($this->message($chat));
        $foreign = $this->stored($project, $user, 'note', 'open');
        $foreign->setSourceId($this->message($this->chat($this->user(), $project, 'Chat of another account')));
        $this->em->flush();

        self::assertSame(['id' => $chat->getId(), 'title' => 'Offers'], $this->fetch($project, $note->getUuid())['sourceChat']);
        self::assertNull($this->fetch($project, $foreign->getUuid())['sourceChat'], 'the chat of another account is never named');
        self::assertNull($this->create($project, ['kind' => 'note', 'title' => 'By hand'])['sourceChat']);

        $chat = $this->em->find(Chat::class, $chat->getId());
        self::assertInstanceOf(Chat::class, $chat);
        $chat->setProjectId(null);
        $this->em->flush();
        self::assertNull($this->fetch($project, $note->getUuid())['sourceChat'], 'a chat that left the project is not named');
    }

    public function testAnItemNamesTheFileItWasReadFromOnlyWhileThatFileIsInTheProject(): void
    {
        $user = $this->signIn();
        $project = $this->project($user);
        $files = [];
        foreach ([$project, $this->project($user)] as $place) {
            $file = (new File())->setUserId((int) $user->getId())->setFilePath('')->setFileType('pdf')->setFileName('Offer.pdf')
                ->setFileSize(1)->setFileMime('application/pdf')->setFileText('x')->setGroupKey($place->getGroupKey())->setStatus('extracted');
            $this->em->persist($file);
            $this->em->flush();
            $this->em->persist(new ProjectFile((int) $file->getId(), (int) $place->getId(), ProjectFile::ORIGIN_UPLOAD, (int) $user->getId()));
            $files[] = (int) $file->getId();
        }
        $items = [];
        foreach ([[$files[0], 'file'], [$files[1], 'file'], [$files[0], 'message'], [null, 'file']] as [$source, $kind]) {
            $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), 'note', 'proposed', 'Offer '.\count($items), $kind, (int) $user->getId());
            $item->setSourceId($source);
            $this->em->persist($item);
            $items[] = $item->getUuid();
        }
        $this->em->flush();

        self::assertSame(['id' => $files[0], 'name' => 'Offer.pdf'], $this->fetch($project, $items[0])['sourceFile']);
        self::assertNull($this->fetch($project, $items[0])['sourceChat']);
        self::assertNull($this->fetch($project, $items[1])['sourceFile'], 'a file of another project is never named');
        self::assertNull($this->fetch($project, $items[2])['sourceFile'], 'a message with the number of a file is not that file');
        $gone = array_map(fn (string $item): bool => $this->fetch($project, $item)['sourceFileGone'], $items);
        self::assertSame([false, true, false, false], $gone, 'only a file that was in the project can be gone, not a text pasted into a chat');
    }

    public function testAKindRefusesFieldsOfAnotherKindAndMissingRequiredOnes(): void
    {
        $project = $this->project($this->signIn());

        foreach ([
            ['kind' => 'note', 'title' => 'x', 'amount' => 3],
            ['kind' => 'date', 'title' => 'no start'],
            ['kind' => 'cost', 'title' => 'no amount'],
            ['kind' => 'task', 'title' => 'x', 'state' => 'done'],
            ['kind' => 'idea', 'title' => 'x'],
            ['kind' => 'date', 'title' => 'x', 'startAt' => '2026-11-30', 'allDay' => false],
            ['kind' => 'date', 'title' => 'x', 'startAt' => 'tomorrow'],
            ['kind' => 'date', 'title' => 'x', 'startAt' => '2026-11-30T10:00Z', 'rrule' => 'FREQ=HOURLY'],
            ['kind' => 'date', 'title' => 'x', 'startAt' => '2026-11-30T10:00Z', 'endAt' => '2026-11-30T09:00Z'],
            ['kind' => 'cost', 'title' => 'x', 'amount' => '-5'],
            ['kind' => 'task', 'title' => '   '],
        ] as $body) {
            $this->send('POST', $project, '', $body);
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus(), json_encode($body, \JSON_THROW_ON_ERROR));
        }
        self::assertSame(0, $this->items()->countInProject((int) $project->getId()));
    }

    public function testChangeFinishDropAndRestoreEachWriteOneLogRow(): void
    {
        $user = $this->signIn();
        $project = $this->project($user);
        $task = $this->create($project, ['kind' => 'task', 'title' => 'Order tiles']);

        $this->send('PATCH', $project, '/'.$task['id'], ['title' => 'Order the wall tiles', 'waiting' => true]);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertNotNull($this->json()['item']['waitingSince']);
        $this->send('PATCH', $project, '/'.$task['id'], ['state' => 'done']);
        $this->send('PATCH', $project, '/'.$task['id'], ['state' => 'open']);
        $this->send('PATCH', $project, '/'.$task['id'], ['state' => 'dropped']);

        self::assertSame('dropped', $this->json()['item']['state']);
        $log = $this->logOf($task['id']);
        self::assertSame(['created', 'updated', 'done', 'restored', 'dropped'], array_map(static fn (ProjectItemLog $l): string => $l->getAction(), $log));
        self::assertNull($log[0]->getBefore());
        self::assertSame('Order tiles', $log[1]->getBefore()['title'] ?? null);
        self::assertSame((int) $user->getId(), $log[4]->getByUserId());
        self::assertNull($log[4]->getStage());
    }

    public function testAProposalIsAcceptedOrRejectedAndANoteIsNeverDone(): void
    {
        $user = $this->signIn();
        $project = $this->project($user);
        $accept = $this->stored($project, $user, ProjectItem::KIND_TASK, ProjectItem::STATE_PROPOSED);
        $reject = $this->stored($project, $user, ProjectItem::KIND_DATE, ProjectItem::STATE_PROPOSED);
        $note = $this->create($project, ['kind' => 'note', 'title' => 'Ben does not like green']);

        $this->send('PATCH', $project, '/'.$accept->getUuid(), ['state' => 'open']);
        $this->send('PATCH', $project, '/'.$reject->getUuid(), ['state' => 'dropped']);
        $this->send('PATCH', $project, '/'.$note['id'], ['state' => 'done']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());

        $proposed = $this->stored($project, $user, ProjectItem::KIND_TASK, ProjectItem::STATE_PROPOSED);
        $this->send('PATCH', $project, '/'.$proposed->getUuid(), ['state' => 'done']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());

        self::assertSame('accepted', $this->logOf($accept->getUuid())[0]->getAction());
        self::assertSame('rejected', $this->logOf($reject->getUuid())[0]->getAction());
    }

    public function testATaskUnderADateMovesWithIt(): void
    {
        $project = $this->project($this->signIn(), 'Europe/Berlin');
        $date = $this->create($project, ['kind' => 'date', 'title' => 'Measuring', 'startAt' => '2026-11-30T10:00']);
        $timed = $this->create($project, ['kind' => 'task', 'title' => 'Clear the wall', 'dueAt' => '2026-11-30T08:00', 'parentId' => $date['id']]);
        $allDay = $this->create($project, ['kind' => 'task', 'title' => 'Buy tape', 'dueAt' => '2026-11-29', 'parentId' => $date['id']]);
        $loose = $this->create($project, ['kind' => 'task', 'title' => 'Not under the date', 'dueAt' => '2026-11-29']);

        $this->send('PATCH', $project, '/'.$date['id'], ['startAt' => '2026-12-01T14:00']);

        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame('2026-12-01T11:00:00+00:00', $this->fetch($project, $timed['id'])['dueAt']);
        self::assertSame('2026-11-30', $this->fetch($project, $allDay['id'])['dueAt']);
        self::assertSame('2026-11-29', $this->fetch($project, $loose['id'])['dueAt']);
        self::assertSame($date['id'], $this->fetch($project, $timed['id'])['parentId']);
        self::assertSame(['created', 'updated'], array_map(static fn (ProjectItemLog $l): string => $l->getAction(), $this->logOf($timed['id'])));
    }

    public function testAParentMustBeTheRightKindInTheSameProject(): void
    {
        $user = $this->signIn();
        $project = $this->project($user);
        $other = $this->project($user);
        $foreignDate = $this->create($other, ['kind' => 'date', 'title' => 'Elsewhere', 'startAt' => '2026-11-30T10:00Z']);
        $decision = $this->create($project, ['kind' => 'decision', 'title' => 'Worktop']);

        $this->send('POST', $project, '', ['kind' => 'task', 'title' => 'x', 'parentId' => $foreignDate['id']]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());
        $this->send('POST', $project, '', ['kind' => 'task', 'title' => 'x', 'parentId' => $decision['id']]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());

        $cost = $this->create($project, ['kind' => 'cost', 'title' => 'Worktop', 'amount' => '1200.5', 'parentId' => $decision['id']]);
        self::assertSame($decision['id'], $cost['parentId']);
        self::assertSame('1200.50', $cost['amount']);
    }

    public function testAnItemIsNotFoundThroughAnotherProjectOrByAnotherPerson(): void
    {
        $owner = $this->signIn();
        $project = $this->project($owner);
        $sibling = $this->project($owner);
        $task = $this->create($project, ['kind' => 'task', 'title' => 'Mine']);

        $this->send('GET', $sibling, '/'.$task['id']);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
        $this->send('PATCH', $sibling, '/'.$task['id'], ['title' => 'Taken']);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());

        $this->signIn();
        $this->send('GET', $project, '/'.$task['id']);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
        $this->send('GET', $project, '');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
        self::assertSame('Mine', $this->items()->findVisible((int) $project->getId(), $task['id'], (int) $owner->getId())?->getTitle());
    }

    public function testAPrivateItemOfAnotherMemberIsInvisible(): void
    {
        $owner = $this->signIn();
        $project = $this->project($owner);
        $private = $this->stored($project, $this->user(), ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN);
        $private->setVisibility(ProjectItem::VISIBILITY_PRIVATE);
        $this->em->flush();
        $shared = $this->create($project, ['kind' => 'task', 'title' => 'Shared']);

        $this->send('GET', $project, '');
        self::assertSame([$shared['id']], array_column($this->json()['items'], 'id'));
        $this->send('GET', $project, '/'.$private->getUuid());
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
        $this->send('PATCH', $project, '/'.$private->getUuid(), ['title' => 'Seen']);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus());
    }

    public function testTheBoardSaysTheStatusAndCountsTheTasksTheCallerSees(): void
    {
        $owner = $this->signIn();
        $project = $this->project($owner);
        $this->create($project, ['kind' => 'task', 'title' => 'Open']);
        $done = $this->create($project, ['kind' => 'task', 'title' => 'Done']);
        $this->send('PATCH', $project, '/'.$done['id'], ['state' => 'done']);
        $dropped = $this->create($project, ['kind' => 'task', 'title' => 'Dropped']);
        $this->send('PATCH', $project, '/'.$dropped['id'], ['state' => 'dropped']);
        $this->create($project, ['kind' => 'date', 'title' => 'Notary', 'startAt' => '2026-11-30T10:00']);
        $this->stored($project, $owner, ProjectItem::KIND_TASK, ProjectItem::STATE_PROPOSED);
        $this->stored($project, $this->user(), ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN)->setVisibility(ProjectItem::VISIBILITY_PRIVATE);
        $this->em->flush();

        $this->client->request('GET', '/api/v1/projects/'.$project->getUuid().'/board');
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame(['success' => true, 'statusText' => null, 'statusAt' => null, 'done' => 1, 'total' => 2], $this->json());

        // The requests above started the kernel again: the project is read afresh before it is changed.
        $project = $this->em->getRepository(Project::class)->find($project->getId());
        self::assertInstanceOf(Project::class, $project);
        $project->writeStatus('The [[item:'.$done['id'].'|notary]] is next.', new \DateTimeImmutable('2026-11-26 14:05:00', new \DateTimeZone('UTC')));
        $this->em->flush();
        $this->client->request('GET', '/api/v1/projects/'.$project->getUuid().'/board');
        self::assertSame(['The [[item:'.$done['id'].'|notary]] is next.', '2026-11-26T14:05:00+00:00'], [$this->json()['statusText'], $this->json()['statusAt']]);

        $this->client->request('GET', '/api/v1/projects/'.$this->project($this->user())->getUuid().'/board');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus(), 'the board of another person');

        $this->client->request('POST', '/api/v1/projects/'.$project->getUuid().'/board/refresh');
        self::assertSame([Response::HTTP_OK, ['success' => true, 'queued' => false]], [$this->httpStatus(), $this->json()], 'the changes of this minute still wait for their own status: nothing is asked for');
        foreach (['{"language": "de"}', '{"language": ["de"]}', '{"language": "xx"}'] as $body) {
            $this->client->request('POST', '/api/v1/projects/'.$project->getUuid().'/board/refresh', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
            self::assertSame([Response::HTTP_OK, false], [$this->httpStatus(), $this->json()['queued']], $body);
        }
        $this->client->request('POST', '/api/v1/projects/'.$this->project($this->user())->getUuid().'/board/refresh');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus(), 'the board of another person');
    }

    public function testListFiltersAndWaitingOnOthers(): void
    {
        $project = $this->project($this->signIn());
        $waiting = $this->create($project, ['kind' => 'task', 'title' => 'Waiting for the offer', 'waiting' => true]);
        $this->create($project, ['kind' => 'task', 'title' => 'Plain']);
        $dropped = $this->create($project, ['kind' => 'task', 'title' => 'Dropped', 'waiting' => true]);
        $this->send('PATCH', $project, '/'.$dropped['id'], ['state' => 'dropped']);
        $this->create($project, ['kind' => 'note', 'title' => 'A fact']);

        $this->send('GET', $project, '?waiting=1');
        self::assertSame([$waiting['id']], array_column($this->json()['items'], 'id'));
        $this->send('GET', $project, '?kind=task');
        self::assertCount(2, $this->json()['items']);
        $this->send('GET', $project, '?state=dropped');
        self::assertSame([$dropped['id']], array_column($this->json()['items'], 'id'));
        $this->send('GET', $project, '?kind=idea');
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());
    }

    public function testALongListComesInParts(): void
    {
        $project = $this->project($this->signIn());
        $this->create($project, ['kind' => 'note', 'title' => 'A fact']);
        $this->newProjectItems($project, array_fill(0, ProjectItemList::PART + 1, []));

        $this->send('GET', $project, '');
        $first = $this->json();
        self::assertCount(ProjectItemList::PART, $first['items']);
        self::assertTrue($first['openLeft'], 'one open task is still to come');
        $this->send('GET', $project, '?after='.$first['next']);
        $second = $this->json();
        self::assertSame(['note', 'task'], array_column($second['items'], 'kind'), 'each part is in board order');
        self::assertSame([null, false], [$second['next'], $second['openLeft']]);
        self::assertCount(ProjectItemList::PART + 2, array_unique(array_column([...$first['items'], ...$second['items']], 'id')));

        $this->send('GET', $project, '?after=5');
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());
        $this->send('GET', $this->project($this->user()), '?after='.$first['next']);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->httpStatus(), 'the project of another person');
    }

    public function testTheProjectHoldsAtMostMaxItems(): void
    {
        $project = $this->project($this->signIn());
        static::getContainer()->get(ConfigRepository::class)->setValue(0, ProjectsConfig::GROUP, ProjectsConfig::MAX_ITEMS, '2');

        $this->create($project, ['kind' => 'task', 'title' => 'One']);
        $this->create($project, ['kind' => 'task', 'title' => 'Two']);
        $this->send('POST', $project, '', ['kind' => 'task', 'title' => 'Three']);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());
        self::assertSame('project_full', $this->json()['code']);
        self::assertSame(2, $this->items()->countInProject((int) $project->getId()));

        $this->send('GET', $project, '');
        $this->send('PATCH', $project, '/'.$this->json()['items'][0]['id'], ['state' => 'dropped']);
        $this->create($project, ['kind' => 'task', 'title' => 'Three']);
        $this->send('POST', $project, '', ['kind' => 'task', 'title' => 'Four']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus(), 'removing one item makes room for one');
    }

    public function testSwitchingAllDayNeedsTheTimesAgain(): void
    {
        $project = $this->project($this->signIn());
        $task = $this->create($project, ['kind' => 'task', 'title' => 'Call', 'dueAt' => '2026-12-02']);

        $this->send('PATCH', $project, '/'.$task['id'], ['allDay' => false]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());
        $this->send('PATCH', $project, '/'.$task['id'], ['allDay' => false, 'dueAt' => '2026-12-02T09:30Z']);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame('2026-12-02T09:30:00+00:00', $this->json()['item']['dueAt']);
    }

    public function testDeletingTheProjectRemovesItsItemsAndLog(): void
    {
        $project = $this->project($this->signIn());
        $task = $this->create($project, ['kind' => 'task', 'title' => 'Gone soon']);
        $projectId = (int) $project->getId();
        $itemId = (int) $this->items()->findOneBy(['uuid' => $task['id']])?->getId();
        self::assertCount(1, $this->logOf($task['id']));

        $this->client->request('DELETE', '/api/v1/projects/'.$project->getUuid());

        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame(0, $this->items()->countInProject($projectId));
        self::assertSame([], static::getContainer()->get(ProjectItemLogRepository::class)->forItem($itemId));
    }

    public function testTheProjectTakesATimeZoneAndCurrency(): void
    {
        $project = $this->project($this->signIn());

        $this->client->request('PATCH', '/api/v1/projects/'.$project->getUuid(), server: ['CONTENT_TYPE' => 'application/json'], content: '{"timezone":"Europe/Vienna","currency":"CHF"}');
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame('Europe/Vienna', $this->json()['project']['timezone']);
        self::assertSame('CHF', $this->json()['project']['currency']);

        $this->client->request('PATCH', '/api/v1/projects/'.$project->getUuid(), server: ['CONTENT_TYPE' => 'application/json'], content: '{"timezone":"Asia/Calcutta"}');
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), 'the older name a browser still gives');
        self::assertSame('Asia/Calcutta', $this->json()['project']['timezone'], 'the name comes back as it was sent');

        foreach (['{"timezone":"Mars/Base"}', '{"timezone":"+05:30"}', '{"timezone":"IST"}', '{"timezone":"asia/calcutta"}', '{"currency":"euro"}', '{"currency":"TBD"}', '{"currency":"€"}'] as $body) {
            $this->client->request('PATCH', '/api/v1/projects/'.$project->getUuid(), server: ['CONTENT_TYPE' => 'application/json'], content: $body);
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());
        }
    }

    public function testAProposedChangeWaitsOnTheItemUntilItIsAcceptedOrRejected(): void
    {
        $user = $this->signIn();
        $project = $this->project($user);
        $task = $this->proposing($this->stored($project, $user, ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN), ['dueAt' => '2026-12-22', 'title' => 'From the chat, later']);
        $other = $this->proposing($this->stored($project, $user, ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN), ['state' => 'done']);

        self::assertSame(['dueAt' => '2026-12-22', 'title' => 'From the chat, later'], $this->fetch($project, $task->getUuid())['proposedChange']);

        $this->send('PATCH', $project, '/'.$task->getUuid(), ['proposedChange' => 'accept', 'title' => 'Mine']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus(), 'a decision travels alone');
        $this->send('PATCH', $project, '/'.$task->getUuid(), ['proposedChange' => 'maybe']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());

        $this->send('PATCH', $project, '/'.$task->getUuid(), ['proposedChange' => 'accept']);
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) $this->client->getResponse()->getContent());
        $accepted = $this->json()['item'];
        self::assertSame(['From the chat, later', '2026-12-22', null], [$accepted['title'], $accepted['dueAt'], $accepted['proposedChange']]);
        $log = $this->logOf($task->getUuid());
        self::assertSame(ProjectItemLog::ACTION_ACCEPTED, end($log)->getAction());
        self::assertSame('From the chat', end($log)->getBefore()['title'] ?? null);

        $this->send('PATCH', $project, '/'.$other->getUuid(), ['proposedChange' => 'reject']);
        self::assertSame(Response::HTTP_OK, $this->httpStatus());
        self::assertSame(['open', null], [$this->json()['item']['state'], $this->json()['item']['proposedChange']], 'a no changes nothing else');
        $log = $this->logOf($other->getUuid());
        self::assertSame(ProjectItemLog::ACTION_REJECTED, end($log)->getAction());

        $this->send('PATCH', $project, '/'.$other->getUuid(), ['proposedChange' => 'accept']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus(), 'nothing waits any more');
    }

    public function testAnAcceptedChangePassesTheSameRulesAsOneByHand(): void
    {
        $user = $this->signIn();
        $project = $this->project($user);
        $note = $this->proposing($this->stored($project, $user, ProjectItem::KIND_NOTE, ProjectItem::STATE_OPEN), ['state' => 'done']);
        $cost = $this->proposing($this->stored($project, $user, ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN), ['amount' => '12.00', 'kind' => 'cost']);
        $done = $this->proposing($this->stored($project, $user, ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN), ['state' => 'done']);

        foreach ([$note, $cost] as $item) {
            $this->send('PATCH', $project, '/'.$item->getUuid(), ['proposedChange' => 'accept']);
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus(), (string) $this->client->getResponse()->getContent());
        }
        self::assertSame('open', $this->fetch($project, $note->getUuid())['state']);

        $this->send('PATCH', $project, '/'.$done->getUuid(), ['proposedChange' => 'accept']);
        self::assertSame(['done', null], [$this->json()['item']['state'], $this->json()['item']['proposedChange']]);
    }

    public function testClosingAnItemByHandTakesItsProposalAway(): void
    {
        $user = $this->signIn();
        $project = $this->project($user);
        $task = $this->proposing($this->stored($project, $user, ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN), ['dueAt' => '2026-12-22']);

        $this->send('PATCH', $project, '/'.$task->getUuid(), ['title' => 'Renamed']);
        self::assertSame(['dueAt' => '2026-12-22'], $this->json()['item']['proposedChange'], 'another edit leaves it');
        $this->send('PATCH', $project, '/'.$task->getUuid(), ['state' => 'done']);
        self::assertNull($this->json()['item']['proposedChange']);
    }

    public function testTheChangesOfAnAnswerAndItsUndoAnswerOverHttp(): void
    {
        $user = $this->signIn();
        $project = $this->project($user);
        $task = $this->stored($project, $user, ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN);
        $row = new ProjectItemLog((int) $project->getId(), (int) $task->getId(), ProjectItemLog::ACTION_CREATED, null, (int) $user->getId(), 1);
        $row->setMessageId(4711);
        $this->em->persist($row);
        $this->em->flush();
        $base = '/api/v1/projects/'.$project->getUuid();

        $this->client->request('GET', $base.'/changes?messageIds=4711,x,-3,4712');
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) $this->client->getResponse()->getContent());
        $answers = $this->json()['answers'];
        self::assertSame([4711], array_column($answers, 'messageId'));
        $change = $answers[0]['changes'][0];
        self::assertSame(['added', 1, false, true], [$change['action'], $change['stage'], $change['undone'], $change['canUndo']]);
        self::assertSame([$task->getUuid(), 'open', null], [$change['item']['id'], $change['item']['state'], $change['item']['proposedChange']]);

        $this->client->request('POST', $base.'/undo', server: ['CONTENT_TYPE' => 'application/json'], content: '{"messageId":"4711"}');
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->httpStatus());

        $this->client->request('POST', $base.'/undo', server: ['CONTENT_TYPE' => 'application/json'], content: '{"messageId":4711}');
        self::assertSame(Response::HTTP_OK, $this->httpStatus(), (string) $this->client->getResponse()->getContent());
        $undone = $this->json();
        self::assertSame([1, 0], [$undone['restored'], $undone['kept']]);
        self::assertSame([true, false, 'dropped'], [$undone['answers'][0]['changes'][0]['undone'], $undone['answers'][0]['changes'][0]['canUndo'], $undone['answers'][0]['changes'][0]['item']['state']]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function proposing(ProjectItem $item, array $fields): ProjectItem
    {
        $item->setProposedChange(['fields' => $fields, 'stage' => 2, 'messageId' => 4711]);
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

    private function chat(User $owner, Project $project, string $title): Chat
    {
        $chat = new Chat();
        $chat->setUserId((int) $owner->getId());
        $chat->setTitle($title);
        $chat->setProjectId((int) $project->getId());
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function message(Chat $chat): int
    {
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setText('The niche is 560 mm')
            ->setDirection('IN')
            ->setTrackingId(1)
            ->setProviderIndex('WEB')
            ->setTopic('CHAT')
            ->setDateTime('20261223100000')
            ->setUnixTimestamp(1_700_000_000);
        $this->em->persist($message);
        $this->em->flush();

        return (int) $message->getId();
    }

    private function stored(Project $project, User $author, string $kind, string $state): ProjectItem
    {
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), $kind, $state, 'From the chat', ProjectItem::SOURCE_MESSAGE, (int) $author->getId());
        if (ProjectItem::KIND_DATE === $kind) {
            $item->setStartAt(new \DateTimeImmutable('2026-11-30 10:00', new \DateTimeZone('UTC')));
        }
        $this->em->persist($item);
        $this->em->flush();

        return $item;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function create(Project $project, array $body): array
    {
        $this->send('POST', $project, '', $body);
        self::assertSame(Response::HTTP_CREATED, $this->httpStatus(), (string) $this->client->getResponse()->getContent());

        return $this->json()['item'];
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(Project $project, string $itemId): array
    {
        $this->send('GET', $project, '/'.$itemId);

        return $this->json()['item'];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, Project $project, string $rest, ?array $body = null): void
    {
        $this->client->request(
            $method,
            '/api/v1/projects/'.$project->getUuid().'/items'.$rest,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: null === $body ? null : json_encode((object) $body, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return list<ProjectItemLog>
     */
    private function logOf(string $itemUuid): array
    {
        $item = $this->items()->findOneBy(['uuid' => $itemUuid]);

        return $item instanceof ProjectItem ? static::getContainer()->get(ProjectItemLogRepository::class)->forItem((int) $item->getId()) : [];
    }

    private function items(): ProjectItemRepository
    {
        return static::getContainer()->get(ProjectItemRepository::class);
    }

    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($decoded) ? $decoded : [];
    }
}
