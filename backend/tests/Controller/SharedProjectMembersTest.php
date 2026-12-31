<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\Group;
use App\Entity\MessageDigest;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Repository\ConfigRepository;
use App\Repository\GroupMemberRepository;
use App\Repository\ProjectMemberFeedRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\StripePriceMap;
use App\Service\Iam\GroupService;
use App\Service\Iam\UserDeletionService;
use App\Service\Project\Calendar\ProjectFeedToken;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\Sharing\ProjectMembers;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Coming into a project, being in it and going out of it. Ana owns the
 * project, Ben is in it, Cem is somebody else.
 */
final class SharedProjectMembersTest extends WebTestCase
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
        static::getContainer()->set(BillingService::class, new BillingService('sk_live_test', new StripePriceMap(['PRO' => 'price_1RealPro'])));
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig(static::getContainer()->get(ConfigRepository::class), '', '1', '1', '1'));
        $this->projectsFor('1');
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->project = $this->newProject($this->ana);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testTheDialogInvitesAPersonAndTheProjectIsInTheirList(): void
    {
        $this->as($this->ana);
        $this->send('POST', '/api/v1/shares', $this->invitation($this->ben));
        self::assertResponseStatusCodeSame(201);
        $this->send('GET', '/api/v1/shares?kind=project&resource='.$this->project->getUuid());
        self::assertSame(['Ben Maler'], array_column($this->answer()['shares'], 'name'));

        $this->as($this->ben);
        $this->send('GET', '/api/v1/projects');
        self::assertSame([['member', true, 'Ana Keller', false]], array_map(static fn (array $p): array => [$p['role'], $p['shared'], $p['owner']['name'], $p['pinned']], $this->answer()['projects']));
        $this->send('GET', '/api/v1/me/shared?kind=project');
        self::assertSame([[$this->project->getUuid(), 'Kitchen', 'edit', 'Ana Keller']], array_map(static fn (array $i): array => [$i['id'], $i['name'], $i['permission'], $i['ownerName']], $this->answer()['items']));
        $this->send('GET', $this->url('/members'));
        self::assertSame([['Ana Keller', 'owner', false, false], ['Ben Maler', 'member', true, true]], array_map(static fn (array $m): array => [$m['name'], $m['role'], $m['isYou'], $m['invited']], $this->answer()['members']));
    }

    public function testAProjectIsNeverSharedWithEveryoneNorAtAnotherLevel(): void
    {
        $this->as($this->ana);
        $this->send('POST', '/api/v1/shares', ['subjectType' => 'everyone', 'subjectId' => 0] + $this->invitation($this->ben));
        self::assertResponseStatusCodeSame(422);
        foreach (['read', 'use', 'manage'] as $level) {
            $this->send('POST', '/api/v1/shares', ['permission' => $level] + $this->invitation($this->ben));
            self::assertResponseStatusCodeSame(422, $level);
        }
        self::assertFalse(static::getContainer()->get(ProjectMembers::class)->isShared($this->project));
    }

    public function testAMemberInvitesAndRemovesNobody(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $cem = $this->newPerson('Cem Yilmaz');
        $this->shareProject($this->project, $this->ana, $cem);
        $this->as($this->ben);

        $this->send('POST', '/api/v1/shares', $this->invitation($this->newPerson('Dora Lang')));
        self::assertResponseStatusCodeSame(422, 'The same answer as for a thing nobody can share.');
        $this->send('DELETE', '/api/v1/shares?'.http_build_query($this->invitation($cem)));
        self::assertResponseStatusCodeSame(403);
        $this->send('GET', '/api/v1/shares?kind=project&resource='.$this->project->getUuid());
        self::assertResponseStatusCodeSame(404);
        self::assertCount(2, static::getContainer()->get(ProjectMembers::class)->idsOf($this->project));
    }

    public function testNobodyIsInvitedWhileTheSwitchIsOff(): void
    {
        $this->switchSharing(writingTogether: false);
        $this->as($this->ana);
        $this->send('POST', '/api/v1/shares', $this->invitation($this->ben));
        self::assertContains($this->client->getResponse()->getStatusCode(), [400, 403]);
        self::assertFalse(static::getContainer()->get(ProjectMembers::class)->isShared($this->project));
        $this->send('GET', '/api/v1/projects');
        self::assertFalse($this->answer()['projects'][0]['shared']);
        self::assertFalse($this->answer()['projects'][0]['sharing'], 'The page has no People tab.');
    }

    /** The People tab is there before anybody was invited, for the owner and for a member. */
    public function testAProjectSaysThatPeopleCanBeInvited(): void
    {
        $this->as($this->ana);
        $this->send('GET', $this->url(''));
        self::assertTrue($this->answer()['project']['sharing']);
        self::assertFalse($this->answer()['project']['shared']);
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->as($this->ben);
        $this->send('GET', $this->url(''));
        self::assertTrue($this->answer()['project']['sharing']);
    }

    /** §0 #237: the plan of the owner counts, not the member's. */
    public function testAFreeAccountTakesPartAndHasNoProjectsOfItsOwn(): void
    {
        $this->ben->setUserLevel(AccountLevel::FREE);
        $this->ana->setUserLevel(AccountLevel::LEGACY_PRO);
        $this->em->flush();
        $this->projectsFor('paid');
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->as($this->ben);

        $this->send('GET', '/api/v1/projects');
        self::assertResponseIsSuccessful();
        self::assertFalse($this->answer()['canCreate']);
        self::assertCount(1, $this->answer()['projects']);
        $this->send('GET', $this->url('/items'));
        self::assertResponseIsSuccessful();
        $this->send('POST', '/api/v1/projects', ['name' => 'My own']);
        self::assertResponseStatusCodeSame(404);

        $this->em->getConnection()->update('BUSER', ['BUSERLEVEL' => AccountLevel::FREE], ['BID' => $this->ana->getId()]);
        $this->em->clear();
        $this->send('GET', $this->url());
        self::assertResponseStatusCodeSame(404);
    }

    public function testANewChatOfAMemberIsTheirsUntilTheyShareIt(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->as($this->ben);
        $this->send('POST', $this->url('/chats'), ['title' => 'Paint']);
        self::assertResponseStatusCodeSame(201);
        $chatId = $this->answer()['chat']['id'];
        self::assertFalse($this->answer()['chat']['shared']);

        $this->as($this->ana);
        $this->send('GET', $this->url('/chats'));
        self::assertSame([], $this->answer()['chats']);
        $this->as($this->ben);
        $this->send('PATCH', $this->url('/chats/'.$chatId), ['sharedWithProject' => true]);
        self::assertResponseIsSuccessful();
        $this->as($this->ana);
        $this->send('GET', $this->url('/chats'));
        self::assertSame([['Paint', true, 'Ben Maler']], array_map(static fn (array $c): array => [$c['title'], $c['shared'], $c['owner']['name']], $this->answer()['chats']));
        $this->send('GET', '/api/v1/chats/'.$chatId);
        self::assertResponseIsSuccessful();
    }

    /** §0 #56. */
    public function testAMemberDeletesTheirOwnNoteAndTheOwnerAny(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $anas = $this->note($this->ana, 'The gas is off');
        $bens = $this->note($this->ben, 'Paint is dry');
        $bens2 = $this->note($this->ben, 'Key is under the mat');

        $this->as($this->ben);
        $this->send('PATCH', $this->url('/items/'.$anas), ['state' => 'dropped']);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', $this->url('/items/answer'), ['items' => [$anas], 'answer' => 'reject']);
        $this->send('GET', $this->url('/items/'.$anas));
        self::assertSame('open', $this->answer()['item']['state']);
        $this->send('PATCH', $this->url('/items/'.$bens), ['state' => 'dropped']);
        self::assertResponseIsSuccessful();
        $this->as($this->ana);
        $this->send('PATCH', $this->url('/items/'.$bens2), ['state' => 'dropped']);
        self::assertResponseIsSuccessful();
    }

    public function testANoteSaysWhoElseWroteIt(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        $this->note($this->ana, 'The gas is off');
        $this->note($this->ben, 'Paint is dry');

        self::assertSame(['Paint is dry' => 'Ben Maler', 'The gas is off' => null], $this->writersFor($this->ana));
        self::assertSame(['Paint is dry' => null, 'The gas is off' => 'Ana Keller'], $this->writersFor($this->ben));
        self::assertStringNotContainsString((string) $this->ana->getMail(), (string) $this->client->getResponse()->getContent());

        // The note stays when its writer is gone, and names nobody.
        $ben = $this->em->find(User::class, $this->ben->getId());
        self::assertInstanceOf(User::class, $ben);
        static::getContainer()->get(UserDeletionService::class)->deleteUser($ben);
        $this->em->clear();
        $this->as($this->ana);
        $this->send('GET', $this->url('/items'));
        $bens = array_values(array_filter($this->answer()['items'], static fn (array $item): bool => 'Paint is dry' === $item['title']));
        foreach ($bens as $note) {
            self::assertFalse($note['mine']);
            self::assertNull($note['addedBy']['name']);
        }
        self::assertCount(1, $bens);
    }

    public function testWhoLeavesLosesEverythingAtOnceAndTheirSharedChatStays(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        [$private, $shared, $token] = $this->bensThings();
        $sharedId = (int) $shared->getId();
        $this->as($this->ben);

        $this->send('DELETE', $this->url('/members/me'));
        self::assertResponseIsSuccessful();

        $this->assertIsOut($this->ben, $token);
        $this->assertHandedOver($sharedId);
        $this->as($this->ben);
        $this->send('GET', '/api/v1/chats/'.$private->getId());
        self::assertResponseIsSuccessful();
        self::assertNull($this->projectOf((int) $private->getId()));
        $this->send('GET', '/api/v1/chats/'.$sharedId);
        self::assertResponseStatusCodeSame(404);
    }

    public function testWhomTheOwnerRemovesIsOutTheSameWay(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        [$private, $shared, $token] = $this->bensThings();
        $this->as($this->ana);

        $this->send('DELETE', '/api/v1/shares?'.http_build_query($this->invitation($this->ben)));
        self::assertResponseIsSuccessful();

        $this->assertIsOut($this->ben, $token);
        $this->assertHandedOver((int) $shared->getId());
        self::assertNull($this->projectOf((int) $private->getId()));
    }

    public function testInvitedAgainAPersonFindsTheSharedChatAsAMember(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        [, $shared] = $this->bensThings();
        $this->shareProject($this->project, $this->ana, $this->ben, false);
        $this->shareProject($this->project, $this->ana, $this->newPerson('Cem Yilmaz'));
        $this->shareProject($this->project, $this->ana, $this->ben);

        // Everybody was out in between, so the first invitation closed the chats again.
        $this->as($this->ana);
        $this->send('PATCH', $this->url('/chats/'.$shared->getId()), ['sharedWithProject' => true]);
        self::assertResponseIsSuccessful();
        $this->as($this->ben);
        $this->send('GET', '/api/v1/chats/'.$shared->getId());
        self::assertResponseIsSuccessful();
    }

    /** §0 #236. */
    public function testAPersonAGroupBringsInLeavesWithTheGroup(): void
    {
        $group = $this->newGroup($this->ana, $this->ben);
        $this->shareProject($this->project, $this->ana, $group);
        [$private, $shared, $token] = $this->bensThings();
        $this->as($this->ben);
        $this->send('GET', $this->url('/members'));
        self::assertSame([['id' => (int) $group->getId(), 'name' => 'Builders']], $this->answer()['members'][1]['groups']);
        self::assertFalse($this->answer()['members'][1]['invited']);

        $this->send('DELETE', $this->url('/members/me'));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('member_by_group', $this->answer()['code']);
        self::assertSame((int) $this->project->getId(), $this->projectOf((int) $private->getId()));

        static::getContainer()->get(GroupService::class)->leave($group, $this->ben);

        $this->assertIsOut($this->ben, $token);
        $this->assertHandedOver((int) $shared->getId());
        self::assertNull($this->projectOf((int) $private->getId()));
    }

    /** @return iterable<string, array{0: \Closure(self, Group): void}> */
    public static function endsOfAGroup(): iterable
    {
        yield 'the owner removes the group' => [static fn (self $test, Group $group) => $test->shareProject($test->project, $test->ana, $group, false)];
        yield 'the group is deleted' => [static fn (self $test, Group $group) => static::getContainer()->get(GroupService::class)->delete($group, $test->ana)];
        yield 'the person is taken out of the group' => [static fn (self $test, Group $group) => static::getContainer()->get(GroupService::class)->removeMember($group, (int) $test->ben->getId(), $test->ana)];
    }

    /** @param \Closure(self, Group): void $end */
    #[DataProvider('endsOfAGroup')]
    public function testEveryEndOfAGroupEndsTheAccess(\Closure $end): void
    {
        $group = $this->newGroup($this->ana, $this->ben);
        $this->shareProject($this->project, $this->ana, $group);
        [$private, $shared, $token] = $this->bensThings();

        $end($this, $group);

        $this->assertIsOut($this->ben, $token);
        $this->assertHandedOver((int) $shared->getId());
        self::assertNull($this->projectOf((int) $private->getId()));
    }

    public function testWhoIsInvitedTwiceStaysWhenOneOfTheTwoEnds(): void
    {
        $group = $this->newGroup($this->ana, $this->ben);
        $this->shareProject($this->project, $this->ana, $group);
        $this->shareProject($this->project, $this->ana, $this->ben);
        [$private, $shared] = $this->bensThings();

        static::getContainer()->get(GroupService::class)->leave($group, $this->ben);

        self::assertSame((int) $this->project->getId(), $this->projectOf((int) $private->getId()));
        self::assertSame((int) $this->ben->getId(), $this->ownerOf((int) $shared->getId()));
        self::assertNull(static::getContainer()->get(GroupMemberRepository::class)->findMembership((int) $group->getId(), (int) $this->ben->getId()));
        $this->as($this->ben);
        $this->send('GET', $this->url());
        self::assertResponseIsSuccessful();
    }

    /** §0 #72: the words of a deleted account go, the chat stays. */
    public function testADeletedAccountLeavesItsSharedChatWithoutItsWords(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        [$private, $shared, $token] = $this->bensThings();
        $ids = [(int) $private->getId(), (int) $shared->getId()];

        static::getContainer()->get(UserDeletionService::class)->deleteUser($this->ben);
        $this->em->clear();

        self::assertSame((int) $this->ana->getId(), $this->ownerOf($ids[1]));
        $texts = $this->em->getConnection()->fetchFirstColumn('SELECT BTEXT FROM BMESSAGES WHERE BCHATID = ? ORDER BY BID', [$ids[1]]);
        self::assertNotContains('The paint is grey.', $texts);
        self::assertContains('Ana answers.', $texts);
        self::assertFalse($this->em->getConnection()->fetchOne('SELECT 1 FROM BCHATS WHERE BID = ?', [$ids[0]]));
        $this->client->request('GET', '/api/v1/projects/feed/'.$token.'.ics');
        self::assertResponseStatusCodeSame(404);
    }

    public function testADeletedProjectLeavesTheMembersTheirChats(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        [$private, $shared, $token] = $this->bensThings();
        $this->as($this->ana);

        $this->send('DELETE', $this->url('?chats=delete'));
        self::assertResponseIsSuccessful();

        foreach ([$private, $shared] as $chat) {
            self::assertSame((int) $this->ben->getId(), $this->ownerOf((int) $chat->getId()));
            self::assertNull($this->projectOf((int) $chat->getId()));
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM BSHARES WHERE BRESOURCEKIND = 'project' AND BRESOURCEID = ?", [$this->project->getUuid()]));
        $this->assertIsOut($this->ben, $token);
        // Nobody reads the chat through the project any more.
        $this->as($this->ana);
        $this->send('GET', '/api/v1/chats/'.$shared->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheOwnersAccountGoesAndTheMembersChatsStay(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        [$private, $shared] = $this->bensThings();

        static::getContainer()->get(UserDeletionService::class)->deleteUser($this->ana);
        $this->em->clear();

        foreach ([$private, $shared] as $chat) {
            self::assertSame((int) $this->ben->getId(), $this->ownerOf((int) $chat->getId()));
            self::assertNull($this->projectOf((int) $chat->getId()));
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM BSHARES WHERE BRESOURCEKIND = 'project' AND BRESOURCEID = ?", [$this->project->getUuid()]));
    }

    public function testSwitchingSharingOffForAWhileThrowsNobodyOut(): void
    {
        $this->shareProject($this->project, $this->ana, $this->ben);
        [$private, $shared] = $this->bensThings();
        $cem = $this->newPerson('Cem Yilmaz');
        $this->shareProject($this->project, $this->ana, $cem);
        $this->switchSharing(writingTogether: false);
        $this->as($this->ben);
        $this->send('GET', $this->url());
        self::assertResponseStatusCodeSame(404);
        $this->send('GET', '/api/v1/chats/'.$private->getId());
        self::assertResponseIsSuccessful();
        // The owner cannot open the chat of a member now: it is not in the list either.
        $this->as($this->ana);
        $this->send('GET', $this->url('/chats'));
        self::assertSame([], $this->answer()['chats']);
        $this->send('GET', '/api/v1/chats/'.$shared->getId());
        self::assertResponseStatusCodeSame(404);

        $this->switchSharing();
        $this->send('GET', $this->url('/chats'));
        self::assertSame(['Paint'], array_column($this->answer()['chats'], 'title'));
        $this->as($this->ben);
        $this->shareProject($this->project, $this->ana, $cem, false);

        self::assertSame((int) $this->project->getId(), $this->projectOf((int) $private->getId()));
        self::assertSame((int) $this->ben->getId(), $this->ownerOf((int) $shared->getId()));
        $this->send('GET', $this->url());
        self::assertResponseIsSuccessful();
    }

    /** @return array{0: Chat, 1: Chat, 2: string} Ben's private chat, the one he shared, and his calendar address */
    private function bensThings(): array
    {
        $private = $this->newChat($this->ben, $this->project)->setTitle('Mine');
        $this->said($private, 'Only for me.');
        $shared = $this->newChat($this->ben, $this->project)->setTitle('Paint');
        $paint = $this->said($shared, 'The paint is grey.');
        $this->said($shared, 'Grey is fine.', null, 'OUT', 50);
        $this->said($shared, 'Ana answers.', $this->ana, 'IN', 40);
        $shared->shareWithProject(true);
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $this->project->getId(), ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN, 'Ben alone', ProjectItem::SOURCE_MESSAGE, (int) $this->ben->getId());
        $item->setVisibility(ProjectItem::VISIBILITY_PRIVATE);
        $this->em->persist($item);
        $this->em->flush();
        $this->em->persist((new MessageDigest())
            ->setId(987_655_000_200)
            ->setUserId((int) $this->ben->getId())
            ->setChatId((int) $shared->getId())
            ->setMessageId((int) $paint->getId())
            ->setTitle('Paint')
            ->setCreated(time()));
        $this->em->flush();
        $token = ProjectFeedToken::create();
        static::getContainer()->get(ProjectMemberFeedRepository::class)->put((int) $this->project->getId(), (int) $this->ben->getId(), ProjectFeedToken::hash($token), '', null, new \DateTimeImmutable(), true);
        $this->client->request('GET', '/api/v1/projects/feed/'.$token.'.ics');
        self::assertResponseIsSuccessful();

        return [$private, $shared, $token];
    }

    private function assertIsOut(User $person, string $token): void
    {
        $this->as($person);
        foreach (['', '/items', '/chats', '/sources', '/search?q=grey', '/board', '/export', '/members'] as $path) {
            $this->send('GET', $this->url($path));
            self::assertResponseStatusCodeSame(404, $path);
        }
        $this->send('GET', '/api/v1/projects');
        self::assertSame([], $this->answer()['projects']);
        $this->client->request('GET', '/api/v1/projects/feed/'.$token.'.ics');
        self::assertResponseStatusCodeSame(404);
        $rows = static fn (string $table, string $column): string => 'SELECT COUNT(*) FROM '.$table.' WHERE BPROJECTID = ? AND '.$column.' = ?';
        $of = [(int) $this->project->getId(), (int) $person->getId()];
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne($rows('BPROJECTMEMBERFEEDS', 'BUSERID'), $of), 'The calendar address goes with its row.');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne($rows('BPROJECTITEMS', 'BCREATEDBY').' AND BVISIBILITY = \'private\'', $of));
        self::assertNotContains((int) $person->getId(), static::getContainer()->get(ProjectMembers::class)->idsOf($this->project));
    }

    /** §0 #235. */
    private function assertHandedOver(int $chatId): void
    {
        self::assertSame((int) $this->ana->getId(), $this->ownerOf($chatId));
        self::assertSame((int) $this->project->getId(), $this->projectOf($chatId));
        $rows = $this->em->getConnection()->fetchAllNumeric('SELECT BUSERID, BAUTHORID, BTEXT FROM BMESSAGES WHERE BCHATID = ? ORDER BY BID', [$chatId]);
        $ana = (int) $this->ana->getId();
        $ben = (int) $this->ben->getId();
        self::assertSame([[$ana, $ben, 'The paint is grey.'], [$ana, $ben, 'Grey is fine.'], [$ana, $ana, 'Ana answers.']], array_map(static fn (array $r): array => [(int) $r[0], (int) $r[1], $r[2]], $rows));
        self::assertSame([0], array_map(intval(...), $this->em->getConnection()->fetchFirstColumn('SELECT BACTIVE FROM BMESSAGEDIGESTS WHERE BCHATID = ?', [$chatId])), 'The other chats of Ben do not find it any more.');
        $this->as($this->ana);
        $this->send('GET', '/api/v1/chats/'.$chatId.'/messages');
        self::assertResponseIsSuccessful();
        self::assertSame([[$ben, null], [null, $ben], [$ana, null]], array_map(static fn (array $m): array => [$m['authorId'], $m['replyTo']], $this->answer()['messages']));
        $this->send('GET', '/api/v1/chats/'.$chatId.'/members');
        self::assertSame([['Ana Keller', 'owner'], ['Ben Maler', 'former']], array_map(static fn (array $m): array => [$m['name'], $m['role']], $this->answer()['members']));
    }

    private function ownerOf(int $chatId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT BUSERID FROM BCHATS WHERE BID = ?', [$chatId]);
    }

    private function projectOf(int $chatId): ?int
    {
        $id = $this->em->getConnection()->fetchOne('SELECT BPROJECTID FROM BCHATS WHERE BID = ?', [$chatId]);

        return null === $id ? null : (int) $id;
    }

    /** @return array<string, string|null> by the title of the note, null for the reader */
    private function writersFor(User $reader): array
    {
        $this->as($reader);
        $this->send('GET', $this->url('/items'));
        $writers = array_map(static fn (array $item): ?string => $item['addedBy']['name'] ?? null, array_column($this->answer()['items'], null, 'title'));
        ksort($writers);

        return $writers;
    }

    private function note(User $who, string $title): string
    {
        $this->as($who);
        $this->send('POST', $this->url('/items'), ['kind' => 'note', 'title' => $title]);
        self::assertResponseStatusCodeSame(201);

        return $this->answer()['item']['id'];
    }

    /** @return array<string, mixed> */
    private function invitation(User $person): array
    {
        return ['kind' => 'project', 'resource' => $this->project->getUuid(), 'subjectType' => 'user', 'subjectId' => (int) $person->getId(), 'permission' => 'edit'];
    }

    private function url(string $path = ''): string
    {
        return '/api/v1/projects/'.$this->project->getUuid().$path;
    }

    private function as(User $person): void
    {
        $this->authenticateClient($this->client, $person);
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $method, string $url, ?array $body = null): void
    {
        $this->client->request($method, $url, server: ['CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function answer(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @param '1'|'paid' $for */
    private function projectsFor(string $for): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, ProjectsConfig::GROUP, ProjectsConfig::ENABLED, $for);
        $this->em->flush();
    }
}
