<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Project\ProjectsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use ICal\ICal;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * A date of the board as a calendar file (PJ56, G35): what is in it, who
 * gets it, and that it is refused like an item that does not exist.
 */
final class ProjectCalendarControllerTest extends WebTestCase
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

    public function testADateComesAsACalendarFileWithItsPlace(): void
    {
        $project = $this->signedInProject();
        $id = $this->createDate($project, ['title' => 'Menu tasting', 'startAt' => '2027-01-14T17:00:00Z', 'endAt' => '2027-01-14T18:30:00Z', 'place' => 'Gasthaus Krone']);

        $this->download($project, $id);

        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('text/calendar; charset=utf-8', strtolower((string) $response->headers->get('Content-Type')));
        self::assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('Menu-tasting.ics', (string) $response->headers->get('Content-Disposition'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $event = self::events((string) $response->getContent())[0];
        self::assertSame([$id, 'Menu tasting', 'Gasthaus Krone'], [$event->uid, $event->summary, $event->location]);
    }

    /** SEQUENCE counts the changes of the time: a new title is not one, an undo is. */
    public function testTheSequenceGrowsWithEachChangeOfTheTime(): void
    {
        $project = $this->signedInProject();
        $id = $this->createDate($project, ['title' => 'Tasting', 'startAt' => '2027-01-14T17:00:00Z']);

        $this->change($project, $id, ['title' => 'Menu tasting']);
        self::assertSame('0', $this->sequence($project, $id));
        $this->change($project, $id, ['startAt' => '2027-01-15T17:00:00Z']);
        self::assertSame('1', $this->sequence($project, $id));
        $this->change($project, $id, ['startAt' => '2027-01-14T17:00:00Z']);
        self::assertSame('2', $this->sequence($project, $id), 'back to the first time is a change too');
        $this->change($project, $id, ['place' => 'Room 1']);
        self::assertSame('2', $this->sequence($project, $id));
    }

    public function testASeriesIsWrittenInTheZoneOfTheProjectElseOfTheScreen(): void
    {
        $project = $this->signedInProject();
        $id = $this->createDate($project, ['title' => 'Yoga', 'startAt' => '2027-01-11T17:00:00Z', 'rrule' => 'FREQ=WEEKLY;BYDAY=MO']);

        $this->download($project, $id, '?timezone=America/New_York');
        self::assertStringContainsString('DTSTART;TZID=America/New_York:20270111T120000', (string) $this->client->getResponse()->getContent());

        $stored = $this->em->find(Project::class, $project->getId());
        self::assertInstanceOf(Project::class, $stored);
        $stored->setTimezone('Europe/Berlin');
        $this->em->flush();
        $this->download($project, $id, '?timezone=America/New_York');
        self::assertStringContainsString('DTSTART;TZID=Europe/Berlin:20270111T180000', (string) $this->client->getResponse()->getContent());
    }

    public function testASeriesIsWrittenInAZoneTheScreenGivesByItsOlderName(): void
    {
        $project = $this->signedInProject();
        $id = $this->createDate($project, ['title' => 'Yoga', 'startAt' => '2027-01-11T17:00:00Z', 'rrule' => 'FREQ=WEEKLY;BYDAY=MO']);

        $this->download($project, $id, '?timezone=Asia/Calcutta');

        $file = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('DTSTART;TZID=Asia/Calcutta:20270111T223000', $file);
        self::assertStringContainsString("TZID:Asia/Calcutta\r\n", $file, 'the file describes the zone it names');
    }

    public function testAnUnknownZoneIsIgnored(): void
    {
        $project = $this->signedInProject();
        $id = $this->createDate($project, ['title' => 'Yoga', 'startAt' => '2027-01-11T17:00:00Z', 'rrule' => 'FREQ=WEEKLY']);

        $this->download($project, $id, '?timezone='.rawurlencode("Mars/Base\r\nX:1"));

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('Mars', (string) $this->client->getResponse()->getContent());
    }

    public function testATitleWithCharactersOfAPathStillHasAName(): void
    {
        $project = $this->signedInProject();
        foreach (['../../etc/50% "off"', '☎️', 'Übergabe / Schlüssel'] as $title) {
            $this->download($project, $this->createDate($project, ['title' => $title, 'startAt' => '2027-01-11T17:00:00Z']));

            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), $title);
            self::assertDoesNotMatchRegularExpression('#[/\\\\]#', (string) $this->client->getResponse()->headers->get('Content-Disposition'), $title);
        }
    }

    public function testWhatIsNoDateOrWasRemovedIsNotFound(): void
    {
        $project = $this->signedInProject();
        $this->send('POST', $project, '', ['kind' => 'task', 'title' => 'Measure', 'dueAt' => '2027-01-11']);
        $task = $this->json()['item']['id'];
        $date = $this->createDate($project, ['title' => 'Tasting', 'startAt' => '2027-01-11T17:00:00Z']);

        $this->download($project, $task);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());

        $this->change($project, $date, ['state' => 'dropped']);
        $this->download($project, $date);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    /** G35: the answer for a date the caller may not see is the one for a date that is not there. */
    public function testADateTheCallerMayNotSeeIsNotFound(): void
    {
        $user = $this->signIn();
        $project = $this->newProject($user);
        $private = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), ProjectItem::KIND_DATE, ProjectItem::STATE_OPEN, 'Surprise', ProjectItem::SOURCE_MANUAL, (int) $this->newUser()->getId());
        $private->setStartAt(new \DateTimeImmutable('2027-01-11 17:00', new \DateTimeZone('UTC')));
        $private->setVisibility(ProjectItem::VISIBILITY_PRIVATE);
        $this->em->persist($private);
        $this->em->flush();

        $this->download($project, $private->getUuid());
        $refused = $this->client->getResponse();
        $this->download($project, Uuid::v4()->toRfc4122());

        self::assertSame(Response::HTTP_NOT_FOUND, $refused->getStatusCode());
        self::assertSame($this->client->getResponse()->getContent(), $refused->getContent());
    }

    public function testWithoutASignInNothingIsRead(): void
    {
        $this->client->request('GET', '/api/v1/projects/'.Uuid::v4()->toRfc4122().'/items/'.Uuid::v4()->toRfc4122().'.ics');

        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
    }

    public function testTheProjectListSaysCalendarFilesAreOn(): void
    {
        $this->signedInProject();
        $this->client->request('GET', '/api/v1/projects');

        self::assertTrue($this->json()['calendarFiles'] ?? null);
    }

    #[TestWith(['0'])]
    #[TestWith(['admins'])]
    public function testWithCalendarFilesOffTheRouteIsNotConfiguredAndTheListSaysSo(string $position): void
    {
        $project = $this->signedInProject();
        $date = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), ProjectItem::KIND_DATE, ProjectItem::STATE_OPEN, 'Tasting', ProjectItem::SOURCE_MANUAL, $project->getUserId());
        $date->setStartAt(new \DateTimeImmutable('2027-01-11 17:00', new \DateTimeZone('UTC')));
        $this->em->persist($date);
        $this->em->flush();
        $this->client->disableReboot();
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig(static::getContainer()->get(ConfigRepository::class), '1', '1', $position));

        $this->download($project, $date->getUuid());
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertSame('feature_not_configured', $this->json()['error'] ?? null);

        $this->client->request('GET', '/api/v1/projects');
        self::assertFalse($this->json()['calendarFiles'] ?? null);
    }

    private function signedInProject(): Project
    {
        return $this->newProject($this->signIn());
    }

    private function signIn(): User
    {
        $user = $this->newUser('project-calendar');
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function createDate(Project $project, array $fields): string
    {
        $this->send('POST', $project, '', ['kind' => 'date'] + $fields);
        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return $this->json()['item']['id'];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function change(Project $project, string $id, array $fields): void
    {
        $this->send('PATCH', $project, '/'.$id, $fields);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    private function download(Project $project, string $id, string $query = ''): void
    {
        $this->send('GET', $project, '/'.$id.'.ics'.$query);
    }

    private function sequence(Project $project, string $id): string
    {
        $this->download($project, $id);

        self::assertSame(1, preg_match('/^SEQUENCE:(\d+)\r$/m', (string) $this->client->getResponse()->getContent(), $found));

        return $found[1];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function send(string $method, Project $project, string $rest, ?array $body = null): void
    {
        $this->client->request($method, '/api/v1/projects/'.$project->getUuid().'/items'.$rest, server: ['CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<\ICal\Event>
     */
    private static function events(string $file): array
    {
        $calendar = new ICal(false, ['defaultTimeZone' => 'UTC']);
        $calendar->initString($file);

        return array_values($calendar->events());
    }
}
