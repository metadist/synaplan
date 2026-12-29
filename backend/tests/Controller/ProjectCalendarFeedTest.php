<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectMemberFeed;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ProjectMemberFeedRepository;
use App\Repository\ProjectRepository;
use App\Service\Http\LimitWindow;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\ProjectService;
use App\Service\Security\EncryptionService;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use ICal\Event;
use ICal\ICal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Sabre\VObject\Reader;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Uid\Uuid;

/**
 * The calendar subscription of a project (PJ37): the address is the only key
 * (G22), the right is asked at every read, and what is read comes back as the
 * same dates from an independent parser (G35).
 */
final class ProjectCalendarFeedTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ProjectFixturesTrait;

    private const NOT_FOUND = '{"error":"Not found"}';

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

    public function testAnAddressComesOnlyWithAClickAndIsShownAgain(): void
    {
        $project = $this->signedInProject();

        self::assertNull($this->address($project, 'GET'));
        $url = $this->address($project);

        self::assertMatchesRegularExpression('#^https?://[^/]+/api/v1/projects/feed/[A-Za-z0-9_-]{43}\.ics$#', (string) $url);
        self::assertSame($url, $this->address($project, 'GET'));
        self::assertSame($url, $this->address($project), 'a second click makes no second address');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testTheDatabaseHoldsNoWorkingAddress(): void
    {
        $url = (string) $this->address($this->signedInProject());

        $row = json_encode($this->db()->fetchAssociative('SELECT * FROM BPROJECTMEMBERFEEDS WHERE BTOKEN = ?', [self::hashOf($url)]), \JSON_THROW_ON_ERROR);

        self::assertStringContainsString(self::hashOf($url), $row);
        self::assertStringNotContainsString(self::tokenOf($url), $row);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->read(str_replace(self::tokenOf($url), self::hashOf($url), $url))->getStatusCode());
    }

    /** After a change of the key the subscription goes on; the dialog has to offer a new address. */
    public function testAnAddressSealedWithAnotherKeyStillWorksButIsNotShown(): void
    {
        $project = $this->signedInProject();
        $url = (string) $this->address($project);
        $other = (new EncryptionService(str_repeat('k', 32), new NullLogger()))->encrypt(self::tokenOf($url), ProjectMemberFeed::tokenPlace($project->getUserId()));
        $this->db()->executeStatement('UPDATE BPROJECTMEMBERFEEDS SET BTOKENSEALED = ? WHERE BTOKEN = ?', [$other, self::hashOf($url)]);

        $this->address($project, 'GET');
        self::assertNull($this->json()['feed']['url']);
        self::assertIsString($this->json()['feed']['createdAt']);
        self::assertSame(Response::HTTP_OK, $this->read($url)->getStatusCode());
        self::assertIsString($this->address($project, 'POST', '/renew'));
    }

    public function testARenewedOrSwitchedOffAddressIsGoneAtOnce(): void
    {
        $project = $this->signedInProject();
        $first = (string) $this->address($project);
        self::assertSame(Response::HTTP_OK, $this->read($first)->getStatusCode());

        $second = (string) $this->address($project, 'POST', '/renew');
        self::assertNotSame($first, $second);
        $this->assertNothingThere($first);
        self::assertSame(Response::HTTP_OK, $this->read($second)->getStatusCode());

        self::assertNull($this->address($project, 'DELETE'));
        $this->assertNothingThere($second);
        self::assertNull($this->address($project, 'GET'));
        self::assertNull($this->address($project, 'DELETE'), 'twice is no error');
    }

    #[TestWith(['x'])]
    #[TestWith(['AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'])]
    #[TestWith(['AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA%0A'])]
    #[TestWith(['%27%20OR%201=1'])]
    public function testAWrongAddressSaysNothing(string $token): void
    {
        $this->assertNothingThere('/api/v1/projects/feed/'.$token.'.ics');
    }

    public function testWithoutAnyZoneASeriesIsWrittenInUtc(): void
    {
        $user = $this->signIn();
        $details = $user->getUserDetails();
        unset($details['timezone']);
        $user->setUserDetails($details);
        $project = $this->newProject($user);
        $this->item($project, 'Yoga', ['start' => '2030-03-18 17:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=MO;COUNT=3']);
        $this->db()->executeStatement('UPDATE BPROJECTS SET BTIMEZONE = NULL WHERE BID = ?', [$project->getId()]);

        $file = (string) $this->read((string) $this->address($project))->getContent();

        self::assertStringContainsString("DTSTART:20300318T170000Z\r\n", $file);
        self::assertStringNotContainsString('TZID', $file);
    }

    /** What is removed leaves the calendar, and its undo brings the same event back. */
    public function testARemovedDateGoesAndComesBackWithItsUid(): void
    {
        $project = $this->signedInProject();
        $date = $this->item($project, 'Tasting', ['start' => '+3 days']);
        $url = (string) $this->address($project);
        $uid = 'UID:'.$date->getUuid();
        self::assertStringContainsString($uid, (string) $this->read($url)->getContent());

        $path = $this->path($project, '/items/'.$date->getUuid());
        foreach (['dropped' => false, 'open' => true, 'done' => true] as $state => $shown) {
            $this->client->request('PATCH', $path, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['state' => $state], \JSON_THROW_ON_ERROR));
            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), $state);
            self::assertSame($shown, str_contains((string) $this->read($url)->getContent(), $uid), $state);
        }
    }

    /** @param \Closure(self, User, Project): mixed $change */
    #[DataProvider('lostRights')]
    public function testTheRightIsAskedAtEveryRead(\Closure $change): void
    {
        $user = $this->signIn();
        $project = $this->newProject($user);
        $url = (string) $this->address($project);
        self::assertSame(Response::HTTP_OK, $this->read($url)->getStatusCode());

        // A fresh kernel, so a switch can still be replaced, kept for the next read.
        static::$kernel->shutdown();
        static::$kernel->boot();
        $this->client->disableReboot();
        $change($this, $user, static::getContainer()->get(ProjectRepository::class)->findById((int) $project->getId()) ?? $project);

        $this->assertNothingThere($url);
    }

    /** @return iterable<string, array{0: \Closure(self, User, Project): mixed}> */
    public static function lostRights(): iterable
    {
        $status = static fn (string $status): \Closure => static fn (self $test, User $user) => $test->db()->executeStatement('UPDATE BUSER SET BACCOUNTSTATUS = ? WHERE BID = ?', [$status, $user->getId()]);
        yield 'account suspended' => [$status(User::ACCOUNT_STATUS_SUSPENDED)];
        yield 'account waiting for payment' => [$status(User::ACCOUNT_STATUS_PENDING_PAYMENT)];
        yield 'account gone' => [static fn (self $test, User $user) => $test->db()->executeStatement('DELETE FROM BUSER WHERE BID = ?', [$user->getId()])];
        yield 'project deleted' => [static fn (self $test, User $user, Project $project) => static::getContainer()->get(ProjectService::class)->delete($project, ProjectService::CHATS_KEEP)];
        yield 'project belongs to somebody else' => [static fn (self $test, User $user, Project $project) => $test->db()->executeStatement('UPDATE BPROJECTS SET BUSERID = 0 WHERE BID = ?', [$project->getId()])];
        yield 'calendar off' => [static fn (self $test) => $test->switches('1', '1', '0')];
        yield 'calendar for administrators only' => [static fn (self $test) => $test->switches('1', '1', 'admins')];
        yield 'board off' => [static fn (self $test) => $test->switches('1', '0', '1')];
        yield 'projects off' => [static fn (self $test) => $test->switches('0', '1', '1')];
    }

    /** G22: each person sees the project through their own eyes, and only their own address. */
    public function testItHoldsWhatIsOpenOrDoneAndNothingElse(): void
    {
        $user = $this->signIn();
        $project = $this->newProject($user);
        $shown = [
            $this->item($project, 'Open date', ['start' => '+3 days']),
            $this->item($project, 'Done date', ['start' => '-3 days', 'state' => ProjectItem::STATE_DONE]),
            $this->item($project, 'My private date', ['start' => '+4 days', 'visibility' => ProjectItem::VISIBILITY_PRIVATE]),
            $this->item($project, 'Old series', ['start' => '-400 days', 'rrule' => 'FREQ=WEEKLY']),
            $this->item($project, 'Long date', ['start' => '-200 days', 'end' => '-10 days']),
            $this->item($project, 'Open task', ['kind' => ProjectItem::KIND_TASK, 'end' => '+5 days']),
            $this->item($project, 'Late task', ['kind' => ProjectItem::KIND_TASK, 'end' => '-300 days']),
        ];
        $somebody = $this->newUser();
        foreach ([
            ['start' => '+3 days', 'state' => ProjectItem::STATE_PROPOSED],
            ['start' => '+3 days', 'state' => ProjectItem::STATE_DROPPED],
            ['start' => '-91 days'],
            ['start' => '+3 days', 'visibility' => ProjectItem::VISIBILITY_PRIVATE, 'by' => (int) $somebody->getId()],
            [],
            ['kind' => ProjectItem::KIND_TASK],
            ['kind' => ProjectItem::KIND_TASK, 'end' => '+5 days', 'state' => ProjectItem::STATE_DONE],
            ['kind' => ProjectItem::KIND_TASK, 'end' => '+5 days', 'state' => ProjectItem::STATE_PROPOSED],
            ['kind' => ProjectItem::KIND_TASK, 'end' => '+5 days', 'visibility' => ProjectItem::VISIBILITY_PRIVATE, 'by' => (int) $somebody->getId()],
            ['kind' => ProjectItem::KIND_DECISION, 'start' => '+3 days'],
            ['kind' => ProjectItem::KIND_NOTE, 'start' => '+3 days'],
        ] as $n => $fields) {
            $this->item($project, 'Hidden '.$n, $fields);
        }
        $this->item($this->newProject($user, 'Garden'), 'Hidden, another project', ['start' => '+3 days']);

        $file = (string) $this->read((string) $this->address($project))->getContent();

        self::assertStringNotContainsString('Hidden', $file);
        self::assertSame(\count($shown), substr_count($file, 'BEGIN:VEVENT'));
        foreach ($shown as $item) {
            self::assertStringContainsString('UID:'.$item->getUuid()."\r\n", $file, $item->getTitle());
        }
    }

    /** A yes that is still asked for is not the date yet. */
    public function testAProposedChangeIsNotShown(): void
    {
        $project = $this->signedInProject();
        $date = $this->item($project, 'Tasting', ['start' => '+3 days']);
        $date->setProposedChange(['fields' => ['title' => 'Moved tasting'], 'stage' => 1, 'messageId' => 0]);
        $this->em->flush();

        $file = (string) $this->read((string) $this->address($project))->getContent();

        self::assertStringContainsString('SUMMARY:Tasting', $file);
        self::assertStringNotContainsString('Moved', $file);
    }

    /** What the owner of the instance decided (§0 #231): all of it, contacts and addresses in the text too. */
    public function testADateSaysEverythingAndNamesTheProject(): void
    {
        $user = $this->signIn();
        $project = $this->newProject($user, "Wedding, Ana; Ben\nX-EVIL:1");
        $date = $this->item($project, 'Tasting', ['start' => '+3 days']);
        $date->setDetail('Ask vogt@example.com');
        $date->setPlace('Gasthaus Krone');
        $date->setContact('Mr Vogt <vogt@example.com>');
        $this->em->flush();

        $response = $this->read((string) $this->address($project));
        $file = (string) $response->getContent();
        $calendar = Reader::read($file);
        $event = self::events($file)[0];

        self::assertSame('text/calendar; charset=utf-8', strtolower((string) $response->headers->get('Content-Type')));
        self::assertSame(['no-referrer', 'nosniff', 'noindex, nofollow'], array_map(static fn (string $name): ?string => $response->headers->get($name), ['Referrer-Policy', 'X-Content-Type-Options', 'X-Robots-Tag']));
        self::assertSame(['Tasting', 'Ask vogt@example.com', 'Gasthaus Krone'], [$event->summary, $event->description, $event->location]);
        self::assertStringContainsString('CONTACT:Mr Vogt <vogt@example.com>', $file);
        self::assertSame('Wedding, Ana; Ben X-EVIL:1', (string) $calendar->select('NAME')[0]);
        self::assertStringNotContainsString("\r\nX-EVIL", $file);
        self::assertSame([], $calendar->validate());
    }

    public function testAMovedDateKeepsItsUidAndCountsUp(): void
    {
        $project = $this->signedInProject();
        $this->client->request('POST', $this->path($project, '/items'), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['kind' => 'date', 'title' => 'Measuring', 'startAt' => '2030-01-14T09:00:00Z'], \JSON_THROW_ON_ERROR));
        $id = $this->json()['item']['id'];
        $url = (string) $this->address($project);
        $before = self::events((string) $this->read($url)->getContent())[0];

        $this->client->request('PATCH', $this->path($project, '/items/'.$id), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['startAt' => '2030-01-15T09:00:00Z'], \JSON_THROW_ON_ERROR));
        $file = (string) $this->read($url)->getContent();
        $after = self::events($file)[0];

        self::assertSame([$id, $id], [$before->uid, $after->uid]);
        self::assertSame(['20300114T090000Z', '20300115T090000Z'], [$before->dtstart, $after->dtstart]);
        self::assertStringContainsString("\r\nSEQUENCE:1\r\n", $file);
    }

    /** §0 #230: the project's zone, else the one of the screen the address was made at, else the profile's. */
    public function testASeriesKeepsItsHourInTheZoneOfTheScreen(): void
    {
        $user = $this->signIn();
        $user->setUserDetails(['timezone' => 'Asia/Tokyo'] + $user->getUserDetails());
        $project = $this->newProject($user);
        $this->item($project, 'Yoga', ['start' => '2030-03-18 17:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=MO;COUNT=3']);
        $this->item($project, 'Pay', ['kind' => ProjectItem::KIND_TASK, 'end' => '2030-03-18 23:30']);
        $this->em->flush();

        $url = (string) $this->address($project, 'POST', '', 'Mars/Base');
        self::assertStringContainsString('DTSTART;TZID=Asia/Tokyo:20300319T020000', (string) $this->read($url)->getContent(), 'an unknown zone is none');

        $url = (string) $this->address($project, 'POST', '/renew', 'Europe/Berlin');
        $file = (string) $this->read($url)->getContent();
        self::assertStringContainsString('DTSTART;TZID=Europe/Berlin:20300318T180000', $file);
        self::assertStringContainsString("DTSTART;VALUE=DATE:20300319\r\n", $file, 'due half past midnight in Berlin');
        $times = array_map(static fn (Event $event): string => gmdate('Y-m-d H:i', (int) $event->additionalProperties['dtstart_array'][2]), array_filter(self::events($file), static fn (Event $event): bool => 'Yoga' === $event->summary));
        self::assertSame(['2030-03-18 17:00', '2030-03-25 17:00', '2030-04-01 16:00'], array_values($times));

        $url = (string) $this->address($project, 'POST', '/renew');
        self::assertStringContainsString('TZID=Europe/Berlin', (string) $this->read($url)->getContent(), 'without a zone the stored one stays');

        $this->db()->executeStatement('UPDATE BPROJECTS SET BTIMEZONE = ? WHERE BID = ?', ['America/New_York', $project->getId()]);
        self::assertStringContainsString('TZID=America/New_York', (string) $this->read($url)->getContent());
    }

    public function testNothingIsSentTwiceWhileNothingChanged(): void
    {
        $project = $this->signedInProject();
        $date = $this->item($project, 'Tasting', ['start' => '+3 days']);
        $url = (string) $this->address($project);
        $first = $this->read($url);
        $etag = (string) $first->headers->get('ETag');
        self::assertStringContainsString('no-cache', (string) $first->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $first->headers->get('Cache-Control'));

        $same = $this->read($url, $etag);
        self::assertSame([Response::HTTP_NOT_MODIFIED, ''], [$same->getStatusCode(), (string) $same->getContent()]);

        // Within the same second, so the time of the change says nothing.
        $this->db()->executeStatement('UPDATE BPROJECTITEMS SET BPLACE = ? WHERE BID = ?', ['Room 1', $date->getId()]);
        self::assertSame(Response::HTTP_OK, $this->read($url, $etag)->getStatusCode());

        $this->address($project, 'DELETE');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->read($url, $etag)->getStatusCode(), 'an ETag opens nothing');
    }

    /** One field at a time and within the same second: a calendar is never told that nothing changed. */
    public function testEveryFieldTheFileShowsMakesANewFile(): void
    {
        $user = $this->signIn();
        $user->setUserDetails(['timezone' => 'Asia/Tokyo'] + $user->getUserDetails());
        $project = $this->newProject($user);
        $date = $this->item($project, 'Yoga', ['start' => '2030-03-18 17:00', 'rrule' => 'FREQ=WEEKLY;COUNT=3']);
        $task = $this->item($project, 'Pay', ['kind' => ProjectItem::KIND_TASK, 'end' => '2030-03-18 23:30']);
        $url = (string) $this->address($project);
        $userId = (int) $user->getId();
        $known = $this->read($url);

        foreach ([
            ['BPROJECTITEMS', 'BTITLE', 'Yoga outside', $date->getId()],
            ['BPROJECTITEMS', 'BDETAIL', 'Bring a mat', $date->getId()],
            ['BPROJECTITEMS', 'BPLACE', 'Room 1', $date->getId()],
            ['BPROJECTITEMS', 'BCONTACT', 'Mr Vogt', $date->getId()],
            ['BPROJECTITEMS', 'BSTARTAT', '2030-03-18 18:00:00', $date->getId()],
            ['BPROJECTITEMS', 'BENDAT', '2030-03-18 19:00:00', $date->getId()],
            ['BPROJECTITEMS', 'BRRULE', 'FREQ=WEEKLY;COUNT=4', $date->getId()],
            ['BPROJECTITEMS', 'BALLDAY', 1, $date->getId()],
            ['BPROJECTITEMS', 'BALLDAY', 0, $date->getId()],
            ['BPROJECTITEMS', 'BENDAT', '2030-03-20 23:30:00', $task->getId()],
            ['BPROJECTITEMS', 'BSTATE', ProjectItem::STATE_DONE, $task->getId()],
            ['BPROJECTITEMS', 'BUPDATED', '2030-01-01 00:00:00', $date->getId()],
            ['BPROJECTS', 'BNAME', 'Another name', $project->getId()],
            ['BUSER', 'BUSERDETAILS', json_encode(['timezone' => 'Asia/Seoul'], \JSON_THROW_ON_ERROR), $userId],
            ['BPROJECTMEMBERFEEDS', 'BTIMEZONE', 'Europe/Berlin', $this->db()->fetchOne('SELECT BID FROM BPROJECTMEMBERFEEDS WHERE BPROJECTID = ?', [$project->getId()])],
            ['BPROJECTS', 'BTIMEZONE', 'America/New_York', $project->getId()],
        ] as [$table, $column, $value, $id]) {
            self::assertSame(1, (int) $this->db()->executeStatement('UPDATE '.$table.' SET '.$column.' = ? WHERE BID = ?', [$value, $id]), $column);
            $now = $this->read($url, (string) $known->headers->get('ETag'));

            self::assertSame(Response::HTTP_OK, $now->getStatusCode(), $table.'.'.$column);
            self::assertNotSame($known->getContent(), $now->getContent(), $table.'.'.$column);
            $known = $now;
        }
        self::assertSame(Response::HTTP_NOT_MODIFIED, $this->read($url, (string) $known->headers->get('ETag'))->getStatusCode());
    }

    /** Nothing but the feed goes without the sign-in of the API, whatever is written around it. */
    public function testOnlyTheFeedIsOutsideTheSignIn(): void
    {
        $map = static::getContainer()->get('security.firewall.map');
        self::assertInstanceOf(FirewallMap::class, $map);
        $firewall = static fn (string $path): ?string => $map->getFirewallConfig(Request::create($path))?->getName();
        $token = str_repeat('A', 43);

        self::assertSame('project_calendar_feed', $firewall('/api/v1/projects/feed/'.$token.'.ics'));
        foreach (['feed', 'feed/', 'feed/'.$token, 'feed/'.$token.'.ics/', 'feed/'.$token.'.ics/items', 'feed/a/b.ics', 'feed/..%2Fx.ics', 'feeds/'.$token.'.ics', 'x/feed/'.$token.'.ics', Uuid::v4()->toRfc4122().'/items/1.ics'] as $other) {
            self::assertSame('api', $firewall('/api/v1/projects/'.$other), $other);
        }

        $url = (string) $this->address($this->signedInProject());
        $this->client->getCookieJar()->clear();
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'PROPFIND', 'REPORT'] as $method) {
            $this->client->request($method, $url);
            self::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $this->client->getResponse()->getStatusCode(), $method);
        }
        foreach (['/', '/items', '%2Fitems'] as $behind) {
            $this->client->request('GET', $url.$behind);
            self::assertFalse($this->client->getResponse()->isSuccessful(), $behind);
            self::assertStringStartsNotWith('BEGIN:VCALENDAR', (string) $this->client->getResponse()->getContent(), $behind);
        }
    }

    /** Whatever happened to the stored address: the dialog says so, no error page, and a new one can be made. */
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['v2:AAAA'])]
    #[TestWith(['not sealed at all'])]
    public function testADamagedSealIsNoError(?string $sealed): void
    {
        $project = $this->signedInProject();
        $url = (string) $this->address($project);
        $this->db()->executeStatement('UPDATE BPROJECTMEMBERFEEDS SET BTOKENSEALED = ? WHERE BTOKEN = ?', [$sealed, self::hashOf($url)]);

        self::assertNull($this->address($project, 'GET'));
        self::assertIsArray($this->json()['feed']);
        self::assertSame(Response::HTTP_OK, $this->read($url)->getStatusCode());
        self::assertIsString($this->address($project, 'POST', '/renew'));
    }

    public function testItNotesWhenACalendarLastAsked(): void
    {
        $project = $this->signedInProject();
        $url = (string) $this->address($project);
        self::assertNull($this->json()['feed']['lastReadAt']);

        $this->read($url);
        $this->address($project, 'GET');

        self::assertEqualsWithDelta(time(), strtotime((string) $this->json()['feed']['lastReadAt']), 60);

        // Within a minute the row is left alone, after it the time moves on.
        foreach (['-20 seconds' => 20, '-2 minutes' => 0] as $last => $age) {
            $this->db()->executeStatement('UPDATE BPROJECTMEMBERFEEDS SET BLASTREADAT = ? WHERE BPROJECTID = ?', [(new \DateTimeImmutable($last, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'), $project->getId()]);
            $this->read($url);
            $this->address($project, 'GET');
            self::assertEqualsWithDelta(time() - $age, strtotime((string) $this->json()['feed']['lastReadAt']), 10, $last);
        }
    }

    /** A cookie, a bearer token or a password a program sends along is not looked at. */
    public function testABrokenSignInDoesNotStandInTheWay(): void
    {
        $url = (string) $this->address($this->signedInProject());

        foreach (['Bearer nonsense', 'Basic '.base64_encode('ana:pw')] as $header) {
            $this->client->request('GET', $url, server: ['HTTP_AUTHORIZATION' => $header]);
            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), $header);
        }
    }

    public function testAnAddressReadTooOftenIsToldWhenToComeBack(): void
    {
        $project = $this->signedInProject();
        $url = (string) $this->address($project);
        $this->client->disableReboot();
        $limiter = new RateLimiterFactory(['id' => 'feed', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '1 hour'], new InMemoryStorage());
        static::getContainer()->set('app.limit_window.project_calendar_feed', new LimitWindow($limiter, 2));

        self::assertSame([200, 200, 429], array_map(fn (): int => $this->read($url)->getStatusCode(), [1, 2, 3]));
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        $this->assertNothingThere('/api/v1/projects/feed/'.str_repeat('A', 43).'.ics');

        // Whoever wore out a leaked address does not lock its owner out of the new one.
        self::assertSame(Response::HTTP_OK, $this->read((string) $this->address($project, 'POST', '/renew'))->getStatusCode());
    }

    /** Two clicks at once: the one that comes second changes and reports nothing. */
    public function testASecondAddressIsNotStoredBesideTheFirst(): void
    {
        $project = $this->signedInProject();
        $url = (string) $this->address($project);
        $feeds = static::getContainer()->get(ProjectMemberFeedRepository::class);

        self::assertFalse($feeds->put((int) $project->getId(), $project->getUserId(), str_repeat('B', 43), '', null, new \DateTimeImmutable(), false));
        self::assertSame($url, $this->address($project, 'GET'));
        self::assertTrue($feeds->put((int) $project->getId(), $project->getUserId(), str_repeat('B', 43), '', null, new \DateTimeImmutable(), true));
        $this->assertNothingThere($url);
    }

    public function testAVeryLargeProjectIsReadInAFewQueries(): void
    {
        $project = $this->signedInProject();
        $this->newProjectItems($project, array_map(static fn (int $n): array => [
            'BKIND' => ProjectItem::KIND_DATE,
            'BTITLE' => 'Date '.$n,
            'BSTARTAT' => gmdate('Y-m-d H:i:s', time() + $n * 3600),
        ], range(1, 5000)));
        $url = (string) $this->address($project);

        $start = microtime(true);
        $response = $this->read($url);
        $full = microtime(true) - $start;
        self::assertSame(5000, substr_count((string) $response->getContent(), 'BEGIN:VEVENT'));
        $start = microtime(true);
        self::assertSame(Response::HTTP_NOT_MODIFIED, $this->read($url, (string) $response->headers->get('ETag'))->getStatusCode());
        $unchanged = microtime(true) - $start;

        self::assertLessThan(20, $full);
        self::assertLessThan($full, $unchanged);
    }

    /** Several people of one project have an address each; nobody's request reaches another's. */
    public function testAnotherAccountNeitherSeesNorEndsIt(): void
    {
        $project = $this->signedInProject();
        $url = (string) $this->address($project);
        $this->signIn();

        foreach ([['GET', ''], ['POST', ''], ['POST', '/renew'], ['DELETE', '']] as [$method, $rest]) {
            $this->client->request($method, $this->path($project, '/calendar-feed'.$rest));
            self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
            self::assertStringNotContainsString(self::tokenOf($url), (string) $this->client->getResponse()->getContent());
        }
        self::assertSame(Response::HTTP_OK, $this->read($url)->getStatusCode());
    }

    private function switches(string $projects, string $board, string $calendar): void
    {
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig(static::getContainer()->get(ConfigRepository::class), $projects, $board, $calendar));
    }

    private function db(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function assertNothingThere(string $url): void
    {
        $response = $this->read($url);

        self::assertSame([Response::HTTP_NOT_FOUND, self::NOT_FOUND], [$response->getStatusCode(), $response->getContent()], $url);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertNull($response->headers->get('ETag'));
    }

    /**
     * @param array{kind?: string, state?: string, start?: string, end?: string, rrule?: string, visibility?: string, by?: int} $fields
     */
    private function item(Project $project, string $title, array $fields): ProjectItem
    {
        $utc = new \DateTimeZone('UTC');
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), $fields['kind'] ?? ProjectItem::KIND_DATE, $fields['state'] ?? ProjectItem::STATE_OPEN, $title, ProjectItem::SOURCE_MANUAL, $fields['by'] ?? $project->getUserId());
        $item->setStartAt(isset($fields['start']) ? new \DateTimeImmutable($fields['start'], $utc) : null);
        $item->setEndAt(isset($fields['end']) ? new \DateTimeImmutable($fields['end'], $utc) : null);
        $item->setRrule($fields['rrule'] ?? null);
        $item->setVisibility($fields['visibility'] ?? ProjectItem::VISIBILITY_PROJECT);
        $this->em->persist($item);
        $this->em->flush();

        return $item;
    }

    private function signedInProject(): Project
    {
        return $this->newProject($this->signIn());
    }

    private function signIn(): User
    {
        $user = $this->newUser('project-feed');
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    private function path(Project $project, string $rest): string
    {
        return '/api/v1/projects/'.$project->getUuid().$rest;
    }

    private function address(Project $project, string $method = 'POST', string $rest = '', ?string $zone = null): ?string
    {
        $this->client->request($method, $this->path($project, '/calendar-feed'.$rest), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['timezone' => $zone], \JSON_THROW_ON_ERROR));
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return $this->json()['feed']['url'] ?? null;
    }

    private function read(string $url, ?string $etag = null): Response
    {
        $this->client->request('GET', $url, server: null === $etag ? [] : ['HTTP_IF_NONE_MATCH' => $etag]);

        return $this->client->getResponse();
    }

    private static function tokenOf(string $url): string
    {
        return basename($url, '.ics');
    }

    private static function hashOf(string $url): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', self::tokenOf($url), true)), '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<Event>
     */
    private static function events(string $file): array
    {
        $calendar = new ICal(false, ['defaultTimeZone' => 'UTC', 'defaultSpan' => 9]);
        $calendar->initString($file);

        return array_values($calendar->events());
    }
}
