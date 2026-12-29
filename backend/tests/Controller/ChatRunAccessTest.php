<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\Run;
use App\Entity\User;
use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use App\Service\Chat\ChatDeletionService;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunAsking;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStepDetail;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Run\RunIds;
use App\Service\Run\RunKeyRemoval;
use App\Service\Run\RunKeys;
use App\Service\Run\RunKeyspace;
use App\Service\Run\RunState;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * A chat run is read and stopped by its id, by the person who started it and
 * by nobody else. A second account that puts the id into the path gets 404,
 * none of the run's events, and the run goes on.
 */
final class ChatRunAccessTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;

    /**
     * Route name => method and path.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const MATRIX = [
        'chat_run_show' => ['GET', '/api/v1/runs/{id}'],
        'chat_run_events' => ['GET', '/api/v1/runs/{id}/events'],
        'chat_run_steps' => ['GET', '/api/v1/runs/{id}/steps'],
        'chat_run_stop' => ['POST', '/api/v1/runs/{id}/stop'],
        'chat_run_answer' => ['POST', '/api/v1/runs/{id}/answer'],
    ];

    private const ANSWERS = '{"answers":[{"id":"budget","option":1}]}';

    private const SECRET_PLAN_LINE = 'Compare the three loan offers of the owner';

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
    public function testAStrangerIsRefusedAndTheOwnersRunGoesOn(string $route): void
    {
        $owner = $this->createUser('chat-run-owner');
        $stranger = $this->createUser('chat-run-stranger');
        $runId = 'chat_run_answer' === $route ? $this->askingRun($owner, $this->chat($owner)) : $this->openRun($owner, $this->chat($owner), Run::STATUS_RUNNING);
        $this->openRun($stranger, $this->chat($stranger), Run::STATUS_RUNNING);

        $this->send($route, $runId, $stranger);
        $body = (string) $this->client->getInternalResponse()->getContent();
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'The stranger was not refused: '.$body);
        self::assertStringNotContainsString(self::SECRET_PLAN_LINE, $body, 'The refusal shows the owner\'s plan.');
        self::assertFalse($this->store()->runs()->cancelRequested($runId), 'The stranger asked the owner\'s run to stop.');
        if ('chat_run_answer' === $route) {
            self::assertNotNull(ChatRunAsking::open($this->store()->load($runId)), 'The stranger answered the owner\'s question.');
        }

        $this->send($route, $runId, $owner);
        $body = (string) $this->client->getInternalResponse()->getContent();
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The owner\'s own call failed, so the fixture proves nothing: '.$body);
    }

    public function testWithoutASignInNothingIsReadOrStopped(): void
    {
        $owner = $this->createUser('chat-run-anon-owner');
        $runId = $this->openRun($owner, $this->chat($owner), Run::STATUS_RUNNING);

        foreach (self::MATRIX as [$method, $path]) {
            $this->client->getCookieJar()->clear();
            $this->client->request($method, strtr($path, ['{id}' => $runId]));
            self::assertSame(401, $this->client->getResponse()->getStatusCode(), $method.' '.$path);
        }
        foreach (['/api/v1/runs?chatId=1', '/api/v1/runs/active'] as $path) {
            $this->client->request('GET', $path);
            self::assertSame(401, $this->client->getResponse()->getStatusCode(), $path);
        }
        self::assertFalse($this->store()->runs()->cancelRequested($runId));
    }

    public function testTheOwnerReadsWhereTheRunStandsAndItsEventsFromACursor(): void
    {
        $owner = $this->createUser('chat-run-reader');
        $chat = $this->chat($owner);
        $runId = $this->openRun($owner, $chat, Run::STATUS_RUNNING);
        $this->authenticateClient($this->client, $owner);

        $this->client->request('GET', '/api/v1/runs/'.$runId);
        $run = $this->json();
        self::assertSame($runId, $run['id'] ?? null);
        self::assertSame($chat->getId(), $run['chatId'] ?? null);
        self::assertSame('running', $run['status'] ?? null);
        self::assertArrayHasKey('startedAt', $run);
        self::assertNull($run['finishedAt'] ?? null);
        self::assertArrayNotHasKey('job', $run, 'The job text is the person\'s message; the card does not need it.');

        $this->client->request('GET', '/api/v1/runs/'.$runId.'/events');
        $all = $this->json();
        self::assertSame('running', $all['status'] ?? null);
        self::assertSame(['run.started', 'plan.updated', 'tool.call'], array_column($all['events'] ?? [], 'event'));
        self::assertSame(self::SECRET_PLAN_LINE, $all['events'][1]['data']['items'][0]['text'] ?? null);

        $this->client->request('GET', '/api/v1/runs/'.$runId.'/events?after=2');
        $rest = $this->json();
        self::assertSame(['tool.call'], array_column($rest['events'] ?? [], 'event'));
        self::assertSame(3, $rest['events'][0]['seq'] ?? null);

        $this->client->request('GET', '/api/v1/runs/'.$runId.'/events?after=-4');
        self::assertCount(3, $this->json()['events'] ?? []);
    }

    public function testTheStepsStayReadableAfterTheEventLogIsGone(): void
    {
        $owner = $this->createUser('chat-run-steps');
        $chat = $this->chat($owner);
        $runId = $this->openRun($owner, $chat, Run::STATUS_COMPLETED);
        $events = static::getContainer()->get(ChatRunEvents::class);
        $call = ['id' => 'call_1', 'name' => 'web_search', 'args' => ['query' => 'loan offers', 'token' => 'fake-token-for-the-test']];
        $events->append($runId, ChatRunEvents::THOUGHT, ChatRunStepDetail::thought(1, 4000, 'Compare them one by one.'));
        $events->append($runId, ChatRunEvents::TEXT, ['text' => 'Not a step.']);
        $events->append($runId, ChatRunEvents::TOOL_RESULT, ChatRunStepDetail::tool($call, ChatToolResult::text('Three offers.'), 120));
        (new RunKeyRemoval(static::getContainer()->get(RunKeys::class), RunKeyspace::runs()))->delete($runId);
        $this->authenticateClient($this->client, $owner);

        $this->client->request('GET', '/api/v1/runs/'.$runId.'/steps');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $body = $this->json();
        self::assertSame('completed', $body['status'] ?? null);
        self::assertSame(['plan.updated', 'thought', 'tool.result'], array_column($body['steps'] ?? [], 'event'));
        self::assertSame('Compare them one by one.', $body['steps'][1]['data']['text'] ?? null);
        self::assertSame('Three offers.', $body['steps'][2]['data']['result'] ?? null);
        self::assertStringNotContainsString('fake-token-for-the-test', (string) $this->client->getResponse()->getContent());
        self::assertGreaterThan(0, $body['steps'][0]['at'] ?? 0);
        self::assertLessThan($body['steps'][2]['seq'], $body['steps'][1]['seq']);
    }

    public function testTheRunsAndTheirStepsGoWithTheirChat(): void
    {
        $owner = $this->createUser('chat-run-steps-gone');
        $chat = $this->chat($owner);
        $kept = $this->chat($owner);
        $runId = $this->openRun($owner, $chat, Run::STATUS_COMPLETED);
        $other = $this->openRun($owner, $kept, Run::STATUS_COMPLETED);
        $steps = static::getContainer()->get(RunStepRepository::class);
        self::assertCount(1, $steps->ofRun($runId, 10));

        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $owner->getId(), $chat);

        self::assertSame([], $steps->ofRun($runId, 10), 'The steps quote the chat; they must not outlive it.');
        self::assertCount(1, $steps->ofRun($other, 10), 'Another chat keeps its steps.');
        $runs = static::getContainer()->get(RunRepository::class);
        self::assertNull($runs->findOneByUuid($runId), 'The run holds the question; it must not outlive the chat.');
        self::assertInstanceOf(Run::class, $runs->findOneByUuid($other), 'Another chat keeps its run.');
        self::assertNull($this->store()->load($runId), 'The checkpoint holds the whole transcript.');
        self::assertNotNull($this->store()->load($other), 'Another chat keeps its checkpoint.');
    }

    /** Nothing else ends such a run: its checkpoint is kept alive for as long as the question waits. */
    public function testARunThatWaitsForAnAnswerGoesWithItsChat(): void
    {
        $owner = $this->createUser('chat-run-asking-gone');
        $chat = $this->chat($owner);
        $runId = $this->askingRun($owner, $chat);

        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $owner->getId(), $chat);

        self::assertNull($this->store()->load($runId));
        self::assertNotContains($runId, array_map(static fn (RunState $run): string => $run->runId(), $this->store()->runs()->activeRuns()), 'The reaper has nothing left to keep alive.');
    }

    public function testNoApprovalStaysOpenForADeletedChat(): void
    {
        $owner = $this->createUser('chat-run-approval-gone');
        $chat = $this->chat($owner);
        $runId = $this->openRun($owner, $chat, Run::STATUS_WAITING);
        $approval = $this->persistEntity(new Approval((int) $owner->getId(), ChatRunApprovals::requestedBy($runId), 'mail_send', 'write', time() + 3600));
        $other = $this->persistEntity(new Approval((int) $owner->getId(), ChatRunApprovals::requestedBy($this->openRun($owner, $this->chat($owner), Run::STATUS_WAITING)), 'mail_send', 'write', time() + 3600));

        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $owner->getId(), $chat);
        $this->em->refresh($approval);
        $this->em->refresh($other);

        self::assertSame(Approval::STATUS_EXPIRED, $approval->getStatus());
        self::assertSame(Approval::STATUS_PENDING, $other->getStatus(), 'Another chat still waits for its answer.');
    }

    public function testStopAsksARunningRunToStopAndLeavesAFinishedOneAlone(): void
    {
        $owner = $this->createUser('chat-run-stopper');
        $chat = $this->chat($owner);
        $running = $this->openRun($owner, $chat, Run::STATUS_RUNNING);
        $finished = $this->openRun($owner, $chat, Run::STATUS_COMPLETED);
        $this->authenticateClient($this->client, $owner);

        $this->client->request('POST', '/api/v1/runs/'.$running.'/stop');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertTrue($this->json()['stopping'] ?? null);
        self::assertTrue($this->store()->runs()->cancelRequested($running));

        $this->client->request('POST', '/api/v1/runs/'.$finished.'/stop');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertFalse($this->json()['stopping'] ?? null);
        self::assertSame('completed', $this->json()['status'] ?? null);
        self::assertFalse($this->store()->runs()->cancelRequested($finished));
    }

    public function testTheOwnerAnswersOnceAndTheRunGoesOn(): void
    {
        $owner = $this->createUser('chat-run-asked');
        $runId = $this->askingRun($owner, $this->chat($owner));
        $this->authenticateClient($this->client, $owner);

        $this->client->request('GET', '/api/v1/runs/'.$runId);
        $shown = $this->json();
        self::assertSame('question', $shown['waitReason'] ?? null);
        self::assertSame('budget', $shown['questions'][0]['id'] ?? null);
        self::assertSame(['up to 500', '500 to 1,000'], $shown['questions'][0]['options'] ?? null);

        $json = ['CONTENT_TYPE' => 'application/json'];
        $this->client->request('POST', '/api/v1/runs/'.$runId.'/answer', [], [], $json, '{"answers":[{"id":"budget","option":9}]}');
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertNotNull(ChatRunAsking::open($this->store()->load($runId)), 'A refused answer must leave the question open.');

        $this->client->request('POST', '/api/v1/runs/'.$runId.'/answer', [], [], $json, self::ANSWERS);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getInternalResponse()->getContent());
        // The test stack runs the next unit at once, so the run is past its question either way.
        self::assertNotSame('waiting_for_you', $this->json()['status'] ?? null);
        self::assertNull($this->json()['questions'] ?? null);
        self::assertNull(ChatRunAsking::open($this->store()->load($runId)));

        $this->client->request('POST', '/api/v1/runs/'.$runId.'/answer', [], [], $json, self::ANSWERS);
        self::assertSame(409, $this->client->getResponse()->getStatusCode(), 'A second answer must be refused.');
    }

    public function testARunThatAsksNothingTakesNoAnswer(): void
    {
        $owner = $this->createUser('chat-run-not-asked');
        $runId = $this->openRun($owner, $this->chat($owner), Run::STATUS_RUNNING);
        $this->authenticateClient($this->client, $owner);

        $this->client->request('POST', '/api/v1/runs/'.$runId.'/answer', [], [], ['CONTENT_TYPE' => 'application/json'], self::ANSWERS);

        self::assertSame(409, $this->client->getResponse()->getStatusCode());
    }

    public function testKeepGoingIsRefusedToAStrangerAndStartsNothing(): void
    {
        $owner = $this->createUser('chat-run-continue-owner');
        $stranger = $this->createUser('chat-run-continue-stranger');
        $chat = $this->chat($owner);
        $runId = $this->openRun($owner, $chat, Run::STATUS_STOPPED);
        $runs = static::getContainer()->get(RunRepository::class);

        $this->authenticateClient($this->client, $stranger);
        $this->client->request('POST', '/api/v1/runs', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['continueFrom' => $runId], \JSON_THROW_ON_ERROR));
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $runs->chatRunsStartedBy((int) $owner->getId(), (int) $chat->getId(), 10), 'The stranger started a run in the owner\'s chat.');
        self::assertSame([], $runs->chatRunsStartedBy((int) $stranger->getId(), (int) $chat->getId(), 10));

        $this->client->getCookieJar()->clear();
        $this->client->request('POST', '/api/v1/runs', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['continueFrom' => $runId], \JSON_THROW_ON_ERROR));
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function testKeepGoingNeedsARunIdAndARunThatCanGoOn(): void
    {
        $owner = $this->createUser('chat-run-continue-rules');
        $chat = $this->chat($owner);
        $running = $this->openRun($owner, $chat, Run::STATUS_RUNNING);
        $this->authenticateClient($this->client, $owner);

        foreach ([[], ['continueFrom' => 'not-a-run-id'], ['continueFrom' => 7]] as $body) {
            $this->client->request('POST', '/api/v1/runs', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));
            self::assertSame(400, $this->client->getResponse()->getStatusCode(), json_encode($body, \JSON_THROW_ON_ERROR));
        }

        $this->client->request('POST', '/api/v1/runs', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['continueFrom' => $running], \JSON_THROW_ON_ERROR));
        self::assertSame(409, $this->client->getResponse()->getStatusCode(), 'A run that still works cannot be continued.');
        self::assertCount(1, static::getContainer()->get(RunRepository::class)->chatRunsStartedBy((int) $owner->getId(), (int) $chat->getId(), 10));

        $this->client->request('GET', '/api/v1/runs/'.$running);
        self::assertFalse($this->json()['continuable'] ?? null);
    }

    public function testTheRunsOfAChatAreListedOnlyToWhoStartedThem(): void
    {
        $owner = $this->createUser('chat-run-lister');
        $stranger = $this->createUser('chat-run-list-stranger');
        $chat = $this->chat($owner);
        $other = $this->chat($owner);
        $first = $this->openRun($owner, $chat, Run::STATUS_COMPLETED);
        $second = $this->openRun($owner, $chat, Run::STATUS_RUNNING);
        $this->openRun($owner, $other, Run::STATUS_RUNNING);

        $this->authenticateClient($this->client, $owner);
        $this->client->request('GET', '/api/v1/runs?chatId='.$chat->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $ids = array_column($this->json()['runs'] ?? [], 'id');
        sort($ids);
        $expected = [$first, $second];
        sort($expected);
        self::assertSame($expected, $ids);

        $this->client->request('GET', '/api/v1/runs');
        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $this->client->getCookieJar()->clear();
        $this->authenticateClient($this->client, $stranger);
        $this->client->request('GET', '/api/v1/runs?chatId='.$chat->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->json()['runs'] ?? null, 'Another account sees none of the chat\'s runs.');
    }

    public function testTheMarksNameTheChatsThatWorkAndTheChatsThatWait(): void
    {
        $owner = $this->createUser('chat-run-marks');
        $stranger = $this->createUser('chat-run-marks-stranger');
        $working = $this->chat($owner);
        $waiting = $this->chat($owner);
        $done = $this->chat($owner);
        $rendering = $this->chat($owner);
        $this->openRun($owner, $working, Run::STATUS_RUNNING);
        $this->openRun($owner, $waiting, Run::STATUS_WAITING);
        $this->openRun($owner, $rendering, Run::STATUS_WAITING, ChatRunState::WAIT_MEDIA);
        $this->openRun($owner, $done, Run::STATUS_COMPLETED);
        $this->openRun($stranger, $this->chat($stranger), Run::STATUS_RUNNING);

        $this->authenticateClient($this->client, $owner);
        $this->client->request('GET', '/api/v1/runs/active');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame([$working->getId(), $rendering->getId()], $this->json()['working'] ?? null, 'A run that waits for its media is still working.');
        self::assertSame([$waiting->getId()], $this->json()['needsYou'] ?? null);
    }

    public function testAnIdThatIsNotAChatRunIsNotFound(): void
    {
        $owner = $this->createUser('chat-run-kinds');
        $this->authenticateClient($this->client, $owner);
        $clock = static::getContainer()->get(ClockInterface::class);
        $research = RunIds::newId($clock);
        $row = new Run($research, Run::KIND_RESEARCH, (int) $owner->getId(), 'web_chat', 'job', 1);
        static::getContainer()->get(RunRepository::class)->save($row);
        $this->runIds[] = $research;

        foreach ([$research, RunIds::newId($clock), 'not-a-run-id'] as $id) {
            $this->client->request('GET', '/api/v1/runs/'.$id);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $id);
        }
    }

    private function send(string $route, string $runId, User $as): void
    {
        [$method, $path] = self::MATRIX[$route];
        $this->client->getCookieJar()->clear();
        $this->authenticateClient($this->client, $as);
        $this->client->request($method, strtr($path, ['{id}' => $runId]), [], [], ['CONTENT_TYPE' => 'application/json'], 'chat_run_answer' === $route ? self::ANSWERS : '{}');

        self::assertSame($route, $this->client->getRequest()->attributes->get('_route'), $method.' '.$path.' reached another route than its row.');
    }

    private function chat(User $owner): Chat
    {
        /** @var Chat $chat */
        $chat = $this->persistEntity((new Chat())->setUserId((int) $owner->getId())->setTitle('Run access'));

        return $chat;
    }

    /** A chat run with its row, its checkpoint and three events, as the starter leaves it. */
    private function openRun(User $owner, Chat $chat, string $status, string $waitReason = ChatRunState::WAIT_APPROVAL): string
    {
        $clock = static::getContainer()->get(ClockInterface::class);
        $now = $clock->now()->getTimestamp();
        $runId = RunIds::newId($clock);
        $this->runIds[] = $runId;
        $state = new ChatRunState($runId, (int) $owner->getId(), (int) $chat->getId(), null, 'test', 'test', 'en', '', [], $now);
        $this->store()->runs()->open($state);

        $row = new Run($runId, Run::KIND_CHAT, (int) $owner->getId(), ChatRunRecords::ORIGIN, 'The owner\'s message', $now);
        $row->setStartedBy((int) $owner->getId());
        $row->setChatId((int) $chat->getId());
        $row->progress($status, Run::STATUS_WAITING === $status ? $waitReason : null, 2, 0, null, $now);
        static::getContainer()->get(RunRepository::class)->save($row);

        $events = static::getContainer()->get(ChatRunEvents::class);
        $events->append($runId, ChatRunEvents::STARTED, ['chat_id' => $chat->getId()]);
        $events->append($runId, ChatRunEvents::PLAN, ['items' => [['text' => self::SECRET_PLAN_LINE, 'state' => ChatRunState::PLAN_ACTIVE]]]);
        $events->append($runId, ChatRunEvents::TOOL_CALL, ['tool' => 'knowledge_search']);

        return $runId;
    }

    /** A run that asked its person one question and waits for the answer. */
    private function askingRun(User $owner, Chat $chat): string
    {
        $clock = static::getContainer()->get(ClockInterface::class);
        $now = $clock->now()->getTimestamp();
        $runId = RunIds::newId($clock);
        $this->runIds[] = $runId;
        $state = new ChatRunState($runId, (int) $owner->getId(), (int) $chat->getId(), null, 'test', 'test', 'en', '', [], $now);
        $questions = ChatRunQuestions::parse(['questions' => [['id' => 'budget', 'text' => 'What is your budget?', 'options' => ['up to 500', '500 to 1,000']]]]);
        self::assertNotNull($questions);
        $state->pending[] = ['id' => 'call_1', 'name' => ChatRunQuestions::NAME, 'args' => [], 'questions' => $questions];
        $state->waitForQuestion();
        $this->store()->runs()->open($state);

        $row = new Run($runId, Run::KIND_CHAT, (int) $owner->getId(), ChatRunRecords::ORIGIN, 'The owner\'s message', $now);
        $row->setStartedBy((int) $owner->getId());
        $row->setChatId((int) $chat->getId());
        $row->progress(Run::STATUS_WAITING, ChatRunState::WAIT_QUESTION, 1, 0, null, $now);
        static::getContainer()->get(RunRepository::class)->save($row);
        static::getContainer()->get(ChatRunEvents::class)->append($runId, ChatRunEvents::STARTED, ['chat_id' => $chat->getId()]);

        return $runId;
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
