<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Chat\Incognito\IncognitoSecret;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatLoopConfig;
use App\Service\Chat\Loop\ChatRunAsking;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Run\RunIds;
use App\Service\Run\RunKeyRemoval;
use App\Service\Run\RunKeys;
use App\Service\Run\RunKeyspace;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * A run of an incognito session is reached by the account that owns the
 * session, with the tab's own secret, and by nobody else: not by another
 * account (even one that learned the secret), not by another tab of the
 * same account, and not without a sign-in. Each of them gets 404, and the
 * run goes on untouched.
 */
final class IncognitoAccessTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;

    /**
     * Route name => method, path, and the owner's status on a run that asks.
     *
     * @var array<string, array{0: string, 1: string, 2: int}>
     */
    private const MATRIX = [
        'incognito_run_show' => ['GET', '/api/v1/incognito/runs/{id}', 200],
        'incognito_run_events' => ['GET', '/api/v1/incognito/runs/{id}/events', 200],
        'incognito_run_stop' => ['POST', '/api/v1/incognito/runs/{id}/stop', 200],
        'incognito_run_answer' => ['POST', '/api/v1/incognito/runs/{id}/answer', 200],
        // A run that still works cannot go on: the owner reaches it and is told so.
        'incognito_run_continue' => ['POST', '/api/v1/incognito/runs/{id}/continue', 409],
    ];

    private const ANSWERS = '{"answers":[{"id":"budget","option":1}]}';

    private const SECRET_QUESTION = 'Which of the three loan offers of the owner';

    private KernelBrowser $client;

    /** @var list<string> */
    private array $runIds = [];

    /** @var list<string> */
    private array $sessions = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        $removal = new RunKeyRemoval(static::getContainer()->get(RunKeys::class), RunKeyspace::runs());
        foreach ($this->runIds as $runId) {
            $removal->delete($runId);
        }
        $this->em->getConnection()->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [ChatLoopConfig::GROUP, ChatLoopConfig::ENABLED]);
        foreach ($this->sessions as $hash) {
            static::getContainer()->get(IncognitoSessions::class)->drop($hash);
        }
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
    public function testOnlyTheOwnerWithTheTabsSecretReachesTheRun(string $route): void
    {
        $owner = $this->createUser('incognito-owner');
        $stranger = $this->createUser('incognito-stranger');
        $secret = $this->secret();
        $runId = $this->askingRun($owner, $secret);
        $ownTab = $this->secret();
        $this->open($stranger, $ownTab);
        $otherTab = $this->secret();
        $this->open($owner, $otherTab);

        foreach ([
            'another account with the owner\'s secret' => [$stranger, $secret],
            'another account with its own session' => [$stranger, $ownTab],
            'another tab of the owner' => [$owner, $otherTab],
            'the owner without a secret' => [$owner, null],
            'the owner with a malformed secret' => [$owner, 'short'],
        ] as $who => [$user, $tab]) {
            $this->send($route, $runId, $user, $tab);
            $body = (string) $this->client->getInternalResponse()->getContent();
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $who.' was not refused: '.$body);
            self::assertStringNotContainsString(self::SECRET_QUESTION, $body, $who.' saw the owner\'s question.');
            self::assertFalse($this->store()->runs()->cancelRequested($runId), $who.' stopped the owner\'s run.');
            self::assertNotNull(ChatRunAsking::open($this->store()->load($runId)), $who.' answered the owner\'s question.');
        }

        $this->send($route, $runId, $owner, $secret);
        $body = (string) $this->client->getInternalResponse()->getContent();
        self::assertSame(self::MATRIX[$route][2], $this->client->getResponse()->getStatusCode(), 'The owner\'s own call failed, so the fixture proves nothing: '.$body);
    }

    public function testWithoutASignInNothingIsReachedOrDeleted(): void
    {
        $owner = $this->createUser('incognito-anon-owner');
        $secret = $this->secret();
        $runId = $this->askingRun($owner, $secret);

        $this->client->getCookieJar()->clear();
        foreach (self::MATRIX as [$method, $path]) {
            $this->client->request($method, strtr($path, ['{id}' => $runId]), [], [], ['HTTP_X_INCOGNITO_SESSION' => $secret]);
            self::assertSame(401, $this->client->getResponse()->getStatusCode(), $method.' '.$path);
        }
        foreach (['/api/v1/incognito/session', '/api/v1/incognito/session/leave'] as $path) {
            $this->client->request('POST', $path, [], [], ['HTTP_X_INCOGNITO_SESSION' => $secret, 'CONTENT_TYPE' => 'application/json'], '{"now":true}');
            self::assertSame(401, $this->client->getResponse()->getStatusCode(), $path);
        }
        self::assertNotNull($this->store()->load($runId));
    }

    public function testASessionBelongsToOneAccount(): void
    {
        $owner = $this->createUser('incognito-session-owner');
        $stranger = $this->createUser('incognito-session-stranger');
        $secret = $this->secret();

        $this->authenticateClient($this->client, $owner);
        $this->client->request('POST', '/api/v1/incognito/session', [], [], ['HTTP_X_INCOGNITO_SESSION' => $secret]);
        self::assertSame(204, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', '/api/v1/incognito/session');
        self::assertSame(400, $this->client->getResponse()->getStatusCode(), 'A sign of life names its session.');

        $this->authenticateClient($this->client, $stranger);
        $this->client->request('POST', '/api/v1/incognito/session', [], [], ['HTTP_X_INCOGNITO_SESSION' => $secret]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'Another account took the session over.');
    }

    public function testATabThatComesBackLearnsTheRunsOfItsSession(): void
    {
        $owner = $this->createUser('incognito-resumer');
        $stranger = $this->createUser('incognito-resume-stranger');
        $secret = $this->secret();
        $runId = $this->askingRun($owner, $secret);
        $json = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_INCOGNITO_SESSION' => $secret];

        $this->authenticateClient($this->client, $stranger);
        $this->client->request('POST', '/api/v1/incognito/session', [], [], $json, '{"resume":true}');
        self::assertResponseStatusCodeSame(404, 'A stranger learned the runs of another account\'s session.');

        $this->authenticateClient($this->client, $owner);
        $this->client->request('POST', '/api/v1/incognito/session', [], [], $json, '{"resume":true}');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['runs' => [$runId]], $this->json());
    }

    public function testLeavingDeletesTheRunAndAStrangerCannotMakeItLeave(): void
    {
        $owner = $this->createUser('incognito-leaver');
        $stranger = $this->createUser('incognito-leave-stranger');
        $secret = $this->secret();
        $runId = $this->askingRun($owner, $secret);
        $json = ['CONTENT_TYPE' => 'application/json'];

        $this->authenticateClient($this->client, $stranger);
        $this->client->request('POST', '/api/v1/incognito/session/leave', [], [], $json + ['HTTP_X_INCOGNITO_SESSION' => $secret], '{"now":true}');
        self::assertSame(204, $this->client->getResponse()->getStatusCode(), 'The answer does not tell a stranger whether the session exists.');
        self::assertNotNull($this->store()->load($runId), 'A stranger ended the owner\'s session.');

        $this->authenticateClient($this->client, $owner);
        // A closing tab cannot set the header: it sends the secret in the body.
        $this->client->request('POST', '/api/v1/incognito/session/leave', [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['session' => $secret, 'now' => true], \JSON_THROW_ON_ERROR));
        self::assertSame(204, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->store()->load($runId), 'The run outlived its session.');
        self::assertFalse(static::getContainer()->get(IncognitoSessions::class)->owns((int) $owner->getId(), $this->hash($secret)));

        $this->send('incognito_run_show', $runId, $owner, $secret);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        // A tab that comes back after the end does not open the session again.
        $this->client->request('POST', '/api/v1/incognito/session', [], [], $json + ['HTTP_X_INCOGNITO_SESSION' => $secret], '{"resume":true}');
        self::assertResponseStatusCodeSame(404);
        self::assertFalse(static::getContainer()->get(IncognitoSessions::class)->owns((int) $owner->getId(), $this->hash($secret)));
    }

    public function testTheOwnerSeesTheRunWithoutAChat(): void
    {
        $owner = $this->createUser('incognito-reader');
        $secret = $this->secret();
        $runId = $this->askingRun($owner, $secret);

        $this->send('incognito_run_show', $runId, $owner, $secret);
        $run = $this->json();

        self::assertSame($runId, $run['id'] ?? null);
        self::assertArrayHasKey('chatId', $run);
        self::assertNull($run['chatId']);
        self::assertArrayHasKey('messageId', $run);
        self::assertNull($run['messageId']);
        self::assertSame('waiting_for_you', $run['status'] ?? null);
        self::assertSame('budget', $run['questions'][0]['id'] ?? null);
        self::assertFalse($run['continuable'] ?? null);
        self::assertSame([], $run['files'] ?? null);
    }

    public function testAStoppedRunKeepsGoingOnceAsANewRunOfTheSession(): void
    {
        $owner = $this->createUser('incognito-keep-going');
        $secret = $this->secret();
        $runId = $this->askingRun($owner, $secret, ChatRunEnd::StoppedByUser);
        static::getContainer()->get(ConfigRepository::class)->setValue(0, ChatLoopConfig::GROUP, ChatLoopConfig::ENABLED, 'on');
        $this->em->flush();

        $this->send('incognito_run_show', $runId, $owner, $secret);
        self::assertTrue($this->json()['continuable'] ?? null);

        $this->send('incognito_run_continue', $runId, $owner, $secret);
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $next = (string) ($this->json()['id'] ?? '');
        $this->runIds[] = $next;
        self::assertNotSame($runId, $next);
        self::assertTrue(static::getContainer()->get(IncognitoSessions::class)->hasRun($this->hash($secret), $next));
        $state = $this->store()->load($next);
        self::assertInstanceOf(ChatRunState::class, $state);
        self::assertSame(0, $state->chatId);
        self::assertSame($this->hash($secret), $state->incognito);

        $this->send('incognito_run_continue', $runId, $owner, $secret);
        self::assertSame(409, $this->client->getResponse()->getStatusCode(), 'An earlier run went on twice.');
    }

    private function send(string $route, string $runId, User $user, ?string $secret): void
    {
        [$method, $path] = self::MATRIX[$route];
        $this->authenticateClient($this->client, $user);
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $secret) {
            $server['HTTP_X_INCOGNITO_SESSION'] = $secret;
        }
        $this->client->request($method, strtr($path, ['{id}' => $runId]), [], [], $server, 'incognito_run_answer' === $route ? self::ANSWERS : '');
    }

    private function askingRun(User $owner, string $secret, ?ChatRunEnd $end = null): string
    {
        $this->open($owner, $secret);
        $clock = static::getContainer()->get(ClockInterface::class);
        $runId = RunIds::newId($clock);
        $this->runIds[] = $runId;
        $state = new ChatRunState($runId, (int) $owner->getId(), 0, null, 'test', 'test', 'en', '', [['role' => 'user', 'content' => 'Compare the offers.']], $clock->now()->getTimestamp());
        $state->incognito = $this->hash($secret);
        if (null === $end) {
            $questions = ChatRunQuestions::parse(['questions' => [['id' => 'budget', 'text' => self::SECRET_QUESTION.'?', 'options' => ['the first', 'the second']]]]);
            self::assertNotNull($questions);
            $state->pending[] = ['id' => 'call_1', 'name' => ChatRunQuestions::NAME, 'args' => [], 'questions' => $questions];
            $state->waitForQuestion();
        } else {
            $state->finish($end);
        }
        $this->store()->runs()->open($state);
        static::getContainer()->get(IncognitoSessions::class)->addRun($this->hash($secret), $runId);
        static::getContainer()->get(ChatRunEvents::class)->append($runId, ChatRunEvents::STARTED, ['chat_id' => 0]);

        return $runId;
    }

    private function open(User $user, string $secret): void
    {
        $hash = $this->hash($secret);
        $this->sessions[] = $hash;
        self::assertTrue(static::getContainer()->get(IncognitoSessions::class)->keepAlive((int) $user->getId(), $hash));
    }

    private function secret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function hash(string $secret): string
    {
        $session = IncognitoSecret::fromHeader($secret);
        self::assertNotNull($session);

        return $session->hash;
    }

    private function store(): ChatRunStore
    {
        return static::getContainer()->get(ChatRunStore::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
