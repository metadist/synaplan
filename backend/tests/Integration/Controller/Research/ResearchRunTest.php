<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Research;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\SearchResultRepository;
use App\Service\Auth\TokenService;
use App\Service\Chat\Stream\StreamMessageMeta;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Research runs through `/api/v1/research` on the kernel, the database and
 * Redis. The test model answers every step (TestResearchStages), the search
 * answers from tests/Fixtures/research/search and the pages are fixture
 * pages, so a run goes from the question to a checked report without the
 * network. The run units go through the sync transport, so the whole run
 * happens inside the start request.
 */
final class ResearchRunTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;
    use ResearchRunFixtures;

    private const QUESTION = 'eu artificial intelligence act';
    private const FIXTURE_URL = 'https://fixture.synaplan.test/ai-act.html';
    private const FIXTURE_TEXT = 'Article 53 of Regulation 2024/1689';
    private const APP_ORIGIN = 'capacitor://localhost';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        $this->forgetResearchRuns();
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testAStartedRunEndsInACheckedReportThatCitesTheFixtureSourceInItsChat(): void
    {
        $this->setResearch(true);
        $user = $this->researcher('research-run');
        [$chat, $question] = $this->chatWithQuestion($user);

        $started = $this->call('POST', '/api/v1/research', ['question' => self::QUESTION, 'depth' => 'quick', 'chat_id' => $chat->getId()]);
        self::assertSame(202, $this->statusCode(), $this->body());
        self::assertMatchesRegularExpression('/^rr_[0-9a-f]{16}$/', $started['id']);

        $run = $this->call('GET', '/api/v1/research/'.$started['id']);
        self::assertSame(200, $this->statusCode(), $this->body());
        self::assertSame('complete', $run['status'], 'The run did not finish: '.json_encode($run['outcome'] ?? null));
        self::assertSame(self::FIXTURE_URL, $run['sources'][0]['url'] ?? null, 'The run did not read the fixture page.');
        self::assertStringContainsString(self::FIXTURE_TEXT.' [e1]', $run['report']['markdown'] ?? '', 'The report does not cite what the fixture page says.');
        self::assertSame('s1', $run['evidence'][0]['source'] ?? null);
        self::assertTrue($run['evidence'][0]['quotes'][0]['verified'] ?? false, 'The quote was not found on the page.');
        self::assertSame(['statements' => 1, 'supported' => 1, 'removed' => 0], $run['check']);

        $this->client->request('GET', '/api/v1/research/'.$started['id'].'/events');
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString("event: complete\n", $this->body(), 'The event stream does not end the run.');

        $reply = static::getContainer()->get(MessageMetaRepository::class)
            ->findMessageInChatByMeta((int) $chat->getId(), StreamMessageMeta::RESEARCH_RUN, $started['id']);
        self::assertInstanceOf(Message::class, $reply, 'The report was not posted to the chat.');
        self::assertStringContainsString(self::FIXTURE_TEXT.' [1].', $reply->getText(), 'The chat reply does not number its citation.');
        $sources = static::getContainer()->get(SearchResultRepository::class)->findByMessage($question);
        self::assertSame([self::FIXTURE_URL], array_map(static fn ($source): string => $source->getUrl(), $sources), 'The chat does not list the cited source under the question.');
    }

    public function testWithResearchOffNoRunStartsWhileAnExistingRunCanStillBeReadStoppedAndDeleted(): void
    {
        $this->setResearch(false);
        $user = $this->createUser('research-off');
        $id = $this->activeRun($user, 'A run from before research was switched off')->ref->id;
        $this->authenticateClient($this->client, $user);

        foreach ([
            ['POST', '/api/v1/research', ['question' => self::QUESTION, 'depth' => 'quick']],
            ['GET', '/api/v1/research/capabilities', null],
            ['POST', '/api/v1/research/'.$id.'/input', ['type' => 'stop_gathering']],
            ['POST', '/api/v1/research/'.$id.'/followups', ['type' => 'question', 'text' => 'And then?']],
        ] as [$method, $path, $body]) {
            $answer = $this->call($method, $path, $body);
            self::assertSame(404, $this->statusCode(), $method.' '.$path.' answered while research is off.');
            self::assertSame('feature_not_configured', $answer['error'] ?? null, $method.' '.$path);
        }
        self::assertSame([$id], array_column($this->call('GET', '/api/v1/research')['runs'], 'id'), 'No run may start while research is off.');

        self::assertSame('briefing', $this->call('GET', '/api/v1/research/'.$id)['status'] ?? null, 'The run cannot be read.');
        $this->client->request('GET', '/api/v1/research/'.$id.'/events');
        self::assertSame(200, $this->statusCode(), 'The run\'s events cannot be read.');
        self::assertSame('stopped', $this->call('POST', '/api/v1/research/'.$id.'/cancel')['status'] ?? null, 'The run cannot be stopped.');
        $this->call('DELETE', '/api/v1/research/'.$id);
        self::assertSame(204, $this->statusCode(), 'The run cannot be deleted.');
        $this->call('GET', '/api/v1/research/'.$id);
        self::assertSame(404, $this->statusCode(), 'The deleted run is still there.');
    }

    /**
     * The administrator's switch under Admin → Research, sent the way the
     * admin page sends it, reaches a member at the very next request.
     */
    public function testTheAdministratorsSwitchReachesAMemberAtTheNextRequest(): void
    {
        $this->setResearch(true);
        $admin = $this->createUser('research-admin')->setUserLevel('ADMIN');
        $this->em->flush();
        $member = $this->createUser('research-member');

        $this->switchAsAdmin($admin, false);
        $this->authenticateClient($this->client, $member);
        $this->call('GET', '/api/v1/research/capabilities');
        self::assertSame(404, $this->statusCode(), 'Research switched off still describes itself to a member.');
        $this->call('POST', '/api/v1/research', ['question' => self::QUESTION, 'depth' => 'quick']);
        self::assertSame(404, $this->statusCode(), 'A member can start a run while research is off.');

        $this->switchAsAdmin($admin, true);
        $this->authenticateClient($this->client, $member);
        $described = $this->call('GET', '/api/v1/research/capabilities');
        self::assertSame(200, $this->statusCode(), $this->body());
        self::assertTrue($described['enabled'] ?? null, 'Research switched on again does not reach the member.');
    }

    /**
     * The mobile app calls from another origin, so the browser asks first
     * whether the start may carry its key. Any website may send it after
     * that: a key finds a run only for the account that started it.
     */
    public function testTheAppStartsARunFromItsOriginAndAKeyFindsOnlyTheRunOfItsOwnAccount(): void
    {
        $this->client->request('OPTIONS', '/api/v1/research', server: [
            'HTTP_ORIGIN' => self::APP_ORIGIN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type,idempotency-key',
        ]);
        self::assertSame(200, $this->statusCode(), $this->body());
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', self::APP_ORIGIN);
        self::assertStringContainsStringIgnoringCase('idempotency-key', (string) $this->client->getResponse()->headers->get('Access-Control-Allow-Headers'));
        self::assertResponseNotHasHeader('Access-Control-Allow-Credentials');

        $this->setResearch(true);
        $first = $this->startFromTheApp($this->researcher('research-app'));
        self::assertSame($first[0], $first[1], 'The repeated start opened a second run.');

        $second = $this->startFromTheApp($this->researcher('research-app-other'));
        self::assertNotSame($first[0], $second[0], 'The key of one account returned the run of another.');
    }

    public function testOneRunMoreThanTheActiveCapIsRefusedUntilTheRunningOneStops(): void
    {
        $this->setResearch(true, maxActiveRuns: 1);
        $user = $this->researcher('research-cap');
        $active = $this->activeRun($user, 'The one run the cap allows')->ref->id;
        $start = ['question' => self::QUESTION, 'depth' => 'quick', 'chat_id' => $this->chatWithQuestion($user)[0]->getId()];

        $refused = $this->call('POST', '/api/v1/research', $start);
        self::assertSame(429, $this->statusCode(), $this->body());
        self::assertSame('too_many', $refused['error']['code'] ?? null, $this->body());
        self::assertSame([$active], array_column($this->call('GET', '/api/v1/research')['runs'], 'id'), 'The refused start left a run behind.');

        $this->call('POST', '/api/v1/research/'.$active.'/cancel');
        self::assertSame(200, $this->statusCode(), $this->body());
        $this->call('POST', '/api/v1/research', $start);
        self::assertSame(202, $this->statusCode(), 'With the active run stopped the cap must let the next one start: '.$this->body());
    }

    /**
     * An account whose chat and sorting go to the test model. The seeded test
     * model has id -1, and research takes only a model id above 0 for a
     * slot, so the account gets its own row of the same test model.
     */
    private function researcher(string $name): User
    {
        $user = $this->createUser($name);
        $model = $this->persistEntity((new Model())
            ->setService('test')
            ->setName('test-model-research')
            ->setTag('chat')
            ->setProviderId('test-model')
            ->setSelectable(0)
            ->setActive(1)
            ->setJson([]));
        $config = static::getContainer()->get(ConfigRepository::class);
        foreach (['CHAT', 'SORT'] as $slot) {
            $config->setValue((int) $user->getId(), 'DEFAULTMODEL', $slot, (string) $model->getId());
        }
        $this->researchUsers[] = (int) $user->getId();
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    /**
     * @return array{0: Chat, 1: Message}
     */
    private function chatWithQuestion(User $user): array
    {
        $chat = $this->persistEntity((new Chat())->setUserId((int) $user->getId())->setTitle('Research')->setSource('web'));
        $question = $this->persistEntity((new Message())
            ->setUserId((int) $user->getId())
            ->setChat($chat)
            ->setTrackingId(time())
            ->setProviderIndex('WEB')
            ->setUnixTimestamp(time() - 60)
            ->setDateTime(date('YmdHis'))
            ->setMessageType('WEB')
            ->setFile(0)
            ->setTopic('CHAT')
            ->setLanguage('en')
            ->setText(self::QUESTION)
            ->setDirection('IN')
            ->setStatus('complete'));

        return [$chat, $question];
    }

    /**
     * The same start sent twice with one key and the token of the account.
     *
     * @return array{0: string, 1: string} the run ids of both answers
     */
    private function startFromTheApp(User $user): array
    {
        $this->client->getCookieJar()->clear();
        $token = static::getContainer()->get(TokenService::class)->generateAccessToken($user);
        $start = ['question' => self::QUESTION, 'depth' => 'quick', 'chat_id' => $this->chatWithQuestion($user)[0]->getId()];
        $ids = [];
        foreach ([1, 2] as $attempt) {
            $this->client->request('POST', '/api/v1/research', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ORIGIN' => self::APP_ORIGIN,
                'HTTP_USER_AGENT' => 'Mozilla/5.0 Synaplan Mobile V4.0',
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'HTTP_IDEMPOTENCY_KEY' => 'app-start-1',
            ], content: json_encode($start, \JSON_THROW_ON_ERROR));
            self::assertSame(202, $this->statusCode(), 'Attempt '.$attempt.': '.$this->body());
            self::assertResponseHeaderSame('Access-Control-Allow-Origin', self::APP_ORIGIN);
            $ids[] = json_decode($this->body(), true, flags: \JSON_THROW_ON_ERROR)['id'];
        }

        return $ids;
    }

    private function switchAsAdmin(User $admin, bool $enabled): void
    {
        $this->authenticateClient($this->client, $admin);
        $saved = $this->call('PUT', '/api/v1/admin/research', ['enabled' => $enabled]);
        self::assertSame(200, $this->statusCode(), $this->body());
        self::assertSame($enabled, $saved['enabled'] ?? null, 'The admin page does not show what was saved.');
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?array $body = null): array
    {
        $this->client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $decoded = json_decode($this->body(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function statusCode(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    private function body(): string
    {
        return (string) $this->client->getInternalResponse()->getContent();
    }
}
