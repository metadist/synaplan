<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Project;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Project\Export\ProjectExportPlaces;
use App\Service\Project\Export\ProjectExportTurn;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The download itself: its headers, its length, its limits and one at a time. */
final class ProjectExportControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ProjectFixturesTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $owner;
    private Project $project;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->beginTransaction();
        $this->owner = $this->newUser('project-export-http');
        $this->project = $this->newProject($this->owner, "Küche \"1/2\"\r\nX-Evil: 1");
        $this->authenticateClient($this->client, $this->owner);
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

    public function testTheZipComesWithItsLengthAndASafeName(): void
    {
        $this->newProjectFile($this->project, 'note.txt', text: 'The niche is 560 mm');

        $this->client->request('GET', $this->url());
        $response = $this->client->getResponse();
        $body = $this->client->getInternalResponse()->getContent();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/zip', $response->headers->get('Content-Type'));
        self::assertSame((string) \strlen($body), $response->headers->get('Content-Length'));
        self::assertStringStartsWith("PK\x03\x04", $body);
        self::assertStringContainsString('The niche is 560 mm', $body);
        self::assertFalse($response->headers->has('X-Evil'));
        self::assertSame(
            'attachment; filename="K_che -1-2- X-Evil- 1.zip"; filename*=utf-8\'\''.rawurlencode('Küche -1-2- X-Evil- 1.zip'),
            $response->headers->get('Content-Disposition'),
        );
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testOnlyOneExportAtATimeAndTheTurnIsGivenBack(): void
    {
        $turn = static::getContainer()->get(ProjectExportTurn::class);
        $running = $turn->take((int) $this->owner->getId());

        self::assertTrue($this->plan()['running']);
        $this->client->request('GET', $this->url());
        self::assertSame(429, $this->client->getResponse()->getStatusCode());
        self::assertSame('export_running', $this->json()['code']);

        $running->release();
        self::assertFalse($this->plan()['running']);
        for ($i = 0; $i < 2; ++$i) {
            $this->client->request('GET', $this->url());
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
        }
        $this->client->request('GET', $this->url().'?group=nowhere');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertFalse($turn->isTaken((int) $this->owner->getId()), 'a refused export gives the turn back');
    }

    public function testAnotherPersonsExportDoesNotWait(): void
    {
        $turn = static::getContainer()->get(ProjectExportTurn::class);
        $theirs = $turn->take((int) $this->newUser('project-export-other')->getId());

        $this->client->request('GET', $this->url());

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $theirs->release();
    }

    public function testAServerThatSendsAsManyExportsAsItMayTellsTheNextPersonAtOnce(): void
    {
        $places = static::getContainer()->get(ProjectExportPlaces::class);
        $turn = static::getContainer()->get(ProjectExportTurn::class);
        self::assertFalse($this->plan()['busy']);
        $others = [];
        for ($i = 0; $i < $places->count(); ++$i) {
            $others[] = $places->take();
        }
        self::assertNotContains(false, $others);

        self::assertSame([false, true], [$this->plan()['running'], $this->plan()['busy']]);
        foreach (['GET', 'HEAD'] as $method) {
            $this->client->request($method, $this->url());
            $response = $this->client->getResponse();
            self::assertSame([503, '60'], [$response->getStatusCode(), $response->headers->get('Retry-After')]);
        }
        $this->client->request('GET', $this->url());
        self::assertSame('export_busy', $this->json()['code']);
        self::assertFalse($turn->isTaken((int) $this->owner->getId()), 'a refused export gives the turn back');

        array_pop($others)?->release();

        self::assertFalse($this->plan()['busy']);
        $this->client->request('HEAD', $this->url());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertFalse($places->areTaken(), 'asking for the size keeps no place');
        $this->client->request('GET', $this->url());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertFalse($places->areTaken(), 'a sent export gives its place back');
        foreach ($others as $place) {
            $place?->release();
        }
    }

    public function testThePersonsOwnExportIsNotABusyServer(): void
    {
        $places = static::getContainer()->get(ProjectExportPlaces::class);
        $running = static::getContainer()->get(ProjectExportTurn::class)->take((int) $this->owner->getId());
        $others = [];
        for ($i = 1; $i < $places->count(); ++$i) {
            $others[] = $places->take();
        }

        self::assertSame([true, false], [$this->plan()['running'], $this->plan()['busy']]);
        $this->client->request('GET', $this->url());
        self::assertSame('export_running', $this->json()['code']);

        $running->release();
        foreach ($others as $place) {
            $place?->release();
        }
    }

    public function testThePlanSaysWhatIsTooLargeAndTheDownloadRefusesIt(): void
    {
        $file = $this->newProjectFile($this->project, 'film.mp4', text: '');
        $file->setFileSize(3 * 1024 * 1024);
        $this->em->flush();
        self::assertFalse($this->plan()['tooLarge'], 'there is no limit by default');

        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'PROJECTS', 'EXPORT_MAX_MB', '2');
        $plan = $this->plan();

        self::assertSame([1, 3 * 1024 * 1024, true], [$plan['files'], $plan['bytes'], $plan['tooLarge']]);
        self::assertSame([['group' => '', 'files' => 1, 'bytes' => 3 * 1024 * 1024, 'tooLarge' => true]], $plan['groups']);
        $this->client->request('GET', $this->url());
        self::assertSame(413, $this->client->getResponse()->getStatusCode());
        self::assertSame('export_too_large', $this->json()['code']);
    }

    private function url(): string
    {
        return '/api/v1/projects/'.$this->project->getUuid().'/export';
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(): array
    {
        $this->client->request('GET', $this->url().'/plan');
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
