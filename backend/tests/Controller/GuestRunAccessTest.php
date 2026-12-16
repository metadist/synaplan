<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\GuestRunController;
use App\Entity\Chat;
use App\Entity\GuestSession;
use App\Entity\Run;
use App\Entity\User;
use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use App\Service\Chat\GuestSessionService;
use App\Service\Chat\Loop\ChatRunAsking;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Loop\GuestTrialUsedUp;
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
use Symfony\Component\Uid\Uuid;

/**
 * Every guest's run belongs to the one account all guests share, so the
 * account proves nothing. A run of a guest's chat is reached with that
 * guest's session and with nothing else: not with another guest's session,
 * not as a signed-in member, not with an expired session, and not without
 * a session. Each of them gets 404, never 401, and the run goes on.
 */
final class GuestRunAccessTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;

    /**
     * Route name => method, path, and the owner's status on a run that asks.
     *
     * @var array<string, array{0: string, 1: string, 2: int}>
     */
    private const MATRIX = [
        'guest_run_show' => ['GET', '/api/v1/guest/runs/{id}', 200],
        'guest_run_events' => ['GET', '/api/v1/guest/runs/{id}/events', 200],
        'guest_run_steps' => ['GET', '/api/v1/guest/runs/{id}/steps', 200],
        'guest_run_stop' => ['POST', '/api/v1/guest/runs/{id}/stop', 200],
        'guest_run_answer' => ['POST', '/api/v1/guest/runs/{id}/answer', 200],
        // A run that still waits cannot go on: the owner reaches it and is told so.
        'guest_run_continue' => ['POST', '/api/v1/guest/runs/{id}/continue', 409],
    ];

    private const ANSWERS = '{"answers":[{"id":"budget","option":1}]}';

    private const SECRET_QUESTION = 'Which of the three loan offers of the guest';

    private KernelBrowser $client;

    /** @var list<string> */
    private array $runIds = [];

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
        $runs = static::getContainer()->get(RunRepository::class);
        static::getContainer()->get(RunStepRepository::class)->deleteForRuns($this->runIds);
        foreach ($this->runIds as $runId) {
            $removal->delete($runId);
            $row = $runs->findOneByUuid($runId);
            if ($row instanceof Run) {
                $this->em->remove($row);
            }
        }
        $this->em->flush();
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
    public function testOnlyTheGuestsOwnSessionReachesTheRun(string $route): void
    {
        $owner = $this->session($this->chat());
        $runId = $this->askingRun($owner);
        $other = $this->session($this->chat());
        $this->askingRun($other);
        $expired = $this->session((int) $owner->getChatId(), time() - 60);
        $member = $this->createUser('guest-run-member');

        foreach ([
            'another guest' => [$other->getSessionId(), null],
            'a session that ran out, even in the same chat' => [$expired->getSessionId(), null],
            'a member without a guest session' => [null, $member],
            'no session at all' => [null, null],
            'an id that is no session' => [Uuid::v4()->toRfc4122(), null],
            'not an id' => ['not-a-session', null],
        ] as $who => [$sessionId, $user]) {
            $this->send($route, $runId, $sessionId, $user);
            $body = (string) $this->client->getInternalResponse()->getContent();
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $who.' was not refused: '.$body);
            self::assertStringNotContainsString(self::SECRET_QUESTION, $body, $who.' read the guest\'s question.');
        }
        self::assertFalse($this->store()->runs()->cancelRequested($runId), 'Someone else stopped the guest\'s run.');
        self::assertNotNull(ChatRunAsking::open($this->store()->load($runId)), 'Someone else answered the guest\'s question.');
        self::assertSame(0, $this->reload($owner)->getMessageCount(), 'Someone else spent the guest\'s messages.');

        $this->send($route, $runId, $owner->getSessionId(), null);
        self::assertSame(self::MATRIX[$route][2], $this->client->getResponse()->getStatusCode(), 'The guest\'s own call failed, so the fixture proves nothing: '.$this->client->getInternalResponse()->getContent());
    }

    public function testTheGuestListsOnlyTheRunsOfItsOwnChat(): void
    {
        $owner = $this->session($this->chat());
        $mine = $this->askingRun($owner);
        $other = $this->session($this->chat());
        $this->askingRun($other);
        $empty = $this->session(null);

        self::assertSame([$mine], $this->list($owner->getSessionId()));
        self::assertSame([], $this->list($empty->getSessionId()), 'A guest without a chat has no runs.');
        foreach ([null, Uuid::v4()->toRfc4122(), $this->session((int) $owner->getChatId(), time() - 60)->getSessionId()] as $sessionId) {
            $this->list($sessionId, 404);
        }
    }

    public function testTheGuestAnswersAndTheRunGoesOn(): void
    {
        $owner = $this->session($this->chat());
        $runId = $this->askingRun($owner);

        $this->send('guest_run_answer', $runId, $owner->getSessionId(), null, '{"answers":[{"id":"budget","option":9}]}');
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertNotNull(ChatRunAsking::open($this->store()->load($runId)));

        $this->send('guest_run_answer', $runId, $owner->getSessionId(), null);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getInternalResponse()->getContent());
        self::assertNull(ChatRunAsking::open($this->store()->load($runId)));

        $this->send('guest_run_answer', $runId, $owner->getSessionId(), null);
        self::assertSame(409, $this->client->getResponse()->getStatusCode(), 'A second answer must be refused.');
    }

    public function testKeepGoingIsRefusedWhenTheFreeMessagesAreUsedUp(): void
    {
        $owner = $this->session($this->chat());
        $owner->setMessageCount($owner->getMaxMessages());
        $this->em->flush();
        $runId = $this->stoppedRun($owner);
        $runs = static::getContainer()->get(RunRepository::class);
        $before = \count($runs->chatRunsStartedBy($this->guestAccountId(), (int) $owner->getChatId(), 10));

        $this->send('guest_run_continue', $runId, $owner->getSessionId(), null);

        self::assertSame(429, $this->client->getResponse()->getStatusCode(), (string) $this->client->getInternalResponse()->getContent());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Your free messages are used up. Sign up to keep going.', $body['error'] ?? null);
        self::assertSame(GuestTrialUsedUp::CODE, $body['code'] ?? null);
        self::assertCount($before, $runs->chatRunsStartedBy($this->guestAccountId(), (int) $owner->getChatId(), 10), 'A used-up guest started a run.');
    }

    public function testARefusedKeepGoingCostsNoMessage(): void
    {
        $owner = $this->session($this->chat());
        $runId = $this->askingRun($owner);

        $this->send('guest_run_continue', $runId, $owner->getSessionId(), null);

        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame(0, $this->reload($owner)->getMessageCount(), 'A run that did not go on was counted as a message.');
    }

    public function testNoGuestRouteSendsASignedOutGuestToTheSignInPage(): void
    {
        $owner = $this->session($this->chat());
        $runId = $this->askingRun($owner);
        $this->client->getCookieJar()->clear();

        foreach (self::MATRIX as [$method, $path]) {
            $this->client->request($method, strtr($path, ['{id}' => $runId]), [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
            self::assertNotSame(401, $this->client->getResponse()->getStatusCode(), $method.' '.$path);
        }
    }

    private function send(string $route, string $runId, ?string $sessionId, ?User $as, ?string $body = null): void
    {
        [$method, $path] = self::MATRIX[$route];
        $this->client->getCookieJar()->clear();
        if (null !== $as) {
            $this->authenticateClient($this->client, $as);
        }
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $sessionId) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', GuestRunController::HEADER))] = $sessionId;
        }
        $this->client->request($method, strtr($path, ['{id}' => $runId]), [], [], $server, $body ?? ('guest_run_answer' === $route ? self::ANSWERS : '{}'));

        self::assertSame($route, $this->client->getRequest()->attributes->get('_route'), $method.' '.$path.' reached another route than its row.');
    }

    /**
     * @return list<string>
     */
    private function list(?string $sessionId, int $status = 200): array
    {
        $this->client->getCookieJar()->clear();
        $server = null === $sessionId ? [] : ['HTTP_X_GUEST_SESSION' => $sessionId];
        $this->client->request('GET', '/api/v1/guest/runs', [], [], $server);
        self::assertSame($status, $this->client->getResponse()->getStatusCode());

        return array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['runs'] ?? [], 'id');
    }

    private function guestAccountId(): int
    {
        $user = static::getContainer()->get(GuestSessionService::class)->getProcessingUser();
        self::assertInstanceOf(User::class, $user);

        return (int) $user->getId();
    }

    private function chat(): int
    {
        /** @var Chat $chat */
        $chat = $this->persistEntity((new Chat())->setUserId($this->guestAccountId())->setTitle('Guest run access'));

        return (int) $chat->getId();
    }

    private function session(?int $chatId, ?int $expires = null): GuestSession
    {
        $session = (new GuestSession())->setSessionId(Uuid::v4()->toRfc4122())->setChatId($chatId)->setMaxMessages(5);
        if (null !== $expires) {
            $session->setExpires($expires);
        }
        /** @var GuestSession $session */
        $session = $this->persistEntity($session);

        return $session;
    }

    private function reload(GuestSession $session): GuestSession
    {
        $fresh = $this->em->getRepository(GuestSession::class)->findOneBy(['sessionId' => $session->getSessionId()]);
        self::assertInstanceOf(GuestSession::class, $fresh);
        $this->em->refresh($fresh);

        return $fresh;
    }

    /** A run of the guest's chat that asked the guest one question and waits. */
    private function askingRun(GuestSession $session): string
    {
        $state = $this->state($session);
        $questions = ChatRunQuestions::parse(['questions' => [['id' => 'budget', 'text' => self::SECRET_QUESTION, 'options' => ['up to 500', '500 to 1,000']]]]);
        self::assertNotNull($questions);
        $state->pending[] = ['id' => 'call_1', 'name' => ChatRunQuestions::NAME, 'args' => [], 'questions' => $questions];
        $state->waitForQuestion();
        $this->store()->runs()->open($state);
        $this->row($state, Run::STATUS_WAITING, ChatRunState::WAIT_QUESTION);
        static::getContainer()->get(ChatRunEvents::class)->append($state->runId, ChatRunEvents::STARTED, ['chat_id' => $state->chatId]);

        return $state->runId;
    }

    private function stoppedRun(GuestSession $session): string
    {
        $state = $this->state($session);
        $this->store()->runs()->open($state);
        $this->row($state, Run::STATUS_STOPPED, null);

        return $state->runId;
    }

    private function state(GuestSession $session): ChatRunState
    {
        $clock = static::getContainer()->get(ClockInterface::class);
        $runId = RunIds::newId($clock);
        $this->runIds[] = $runId;

        return new ChatRunState($runId, $this->guestAccountId(), (int) $session->getChatId(), null, 'test', 'test', 'en', '', [], $clock->now()->getTimestamp());
    }

    private function row(ChatRunState $state, string $status, ?string $waitReason): void
    {
        $now = static::getContainer()->get(ClockInterface::class)->now()->getTimestamp();
        $row = new Run($state->runId, Run::KIND_CHAT, $state->userId, ChatRunRecords::ORIGIN, 'The guest\'s message', $now);
        $row->setStartedBy($state->userId);
        $row->setChatId((int) $state->chatId);
        $row->progress($status, $waitReason, 1, 0, null, $now);
        static::getContainer()->get(RunRepository::class)->save($row);
    }

    private function store(): ChatRunStore
    {
        return static::getContainer()->get(ChatRunStore::class);
    }
}
