<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Research;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Security\ApiKeyScope;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouteCollection;

/**
 * A second account cannot read, steer, stop, follow up or delete another
 * account's research run by putting its id into the path, signed in to the
 * app (`/api/v1/research/{id}`) or with an API key (`/v1/research/{id}`).
 * Each row asks as the stranger first, who gets 404 and none of the owner's
 * question, and the owner's run is left as it was; then the owner asks the
 * same and gets the row's status, which proves the run was there.
 */
final class ResearchRunAccessTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;
    use ResearchRunFixtures;

    /**
     * Route name => method, path, JSON body, the owner's status.
     *
     * @var array<string, array{0: string, 1: string, 2: string|null, 3: int}>
     */
    private const MATRIX = [
        'api_research_show' => ['GET', '/api/v1/research/{id}', null, 200],
        'api_research_events' => ['GET', '/api/v1/research/{id}/events', null, 200],
        'api_research_input' => ['POST', '/api/v1/research/{id}/input', '{"type":"stop_gathering"}', 200],
        // 409: a follow-up waits until the run finishes; the run is looked up as the caller's first.
        'api_research_followups' => ['POST', '/api/v1/research/{id}/followups', '{"type":"question","text":"And then?"}', 409],
        'api_research_cancel' => ['POST', '/api/v1/research/{id}/cancel', null, 200],
        'api_research_delete' => ['DELETE', '/api/v1/research/{id}', null, 204],
        'v1_research_show' => ['GET', '/v1/research/{id}', null, 200],
        'v1_research_events' => ['GET', '/v1/research/{id}/events', null, 200],
        'v1_research_input' => ['POST', '/v1/research/{id}/input', '{"type":"stop_gathering"}', 200],
        // 409: as above.
        'v1_research_followups' => ['POST', '/v1/research/{id}/followups', '{"type":"question","text":"And then?"}', 409],
        'v1_research_cancel' => ['POST', '/v1/research/{id}/cancel', null, 200],
        'v1_research_delete' => ['DELETE', '/v1/research/{id}', null, 204],
    ];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->setResearch(true);
    }

    protected function tearDown(): void
    {
        $this->forgetResearchRuns();
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public static function probedRoutes(RouteCollection $routes): array
    {
        return array_keys(self::MATRIX);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rows(): iterable
    {
        foreach (array_keys(self::MATRIX) as $route) {
            yield $route => [$route];
        }
    }

    #[DataProvider('rows')]
    public function testAStrangerIsRefusedAndTheOwnersRunStaysAsItWas(string $route): void
    {
        // API keys belong to a paid plan.
        $owner = $this->createUser('research-owner')->setUserLevel('PRO');
        $stranger = $this->createUser('research-stranger')->setUserLevel('PRO');
        $this->em->flush();
        $question = 'Owner research question '.bin2hex(random_bytes(4));
        $id = $this->activeRun($owner, $question)->ref->id;
        $this->activeRun($stranger, 'The stranger\'s own research');

        $this->send($route, $id, $stranger);
        $body = (string) $this->client->getInternalResponse()->getContent();
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'The stranger was not refused: '.$body);
        self::assertStringNotContainsString($question, $body, 'The refusal shows the owner\'s question.');
        $store = $this->researchStore();
        self::assertSame('briefing', $store->load($id)?->status->value, 'The stranger changed or deleted the owner\'s run.');
        self::assertFalse($store->stopRequested($id), 'The stranger asked the owner\'s run to stop.');
        self::assertFalse($store->writeNowRequested($id), 'The stranger asked the owner\'s run to write now.');

        $this->send($route, $id, $owner);
        $body = (string) $this->client->getInternalResponse()->getContent();
        self::assertSame(self::MATRIX[$route][3], $this->client->getResponse()->getStatusCode(), 'The owner\'s own call failed, so the fixture proves nothing: '.$body);
        if (str_ends_with($route, '_show')) {
            self::assertStringContainsString($question, $body, 'The owner\'s answer does not show the owner\'s run.');
        }
    }

    private function send(string $route, string $id, User $as): void
    {
        [$method, $path, $body] = self::MATRIX[$route];
        $server = ['CONTENT_TYPE' => 'application/json'];
        $this->client->getCookieJar()->clear();
        if (str_starts_with($route, 'v1_')) {
            $server['HTTP_X_API_KEY'] = $this->apiKey($as);
        } else {
            $this->authenticateClient($this->client, $as);
        }
        $this->client->request($method, strtr($path, ['{id}' => $id]), server: $server, content: $body);

        self::assertSame($route, $this->client->getRequest()->attributes->get('_route'), $method.' '.$path.' reached another route than its row.');
    }

    private function apiKey(User $owner): string
    {
        $plain = 'sk_'.bin2hex(random_bytes(16));
        $this->persistEntity((new ApiKey())
            ->setOwner($owner)
            ->setKey($plain)
            ->setStatus('active')
            ->setName('Research access probe')
            ->setScopes([ApiKeyScope::DESKTOP_MESSAGES]));

        return $plain;
    }
}
