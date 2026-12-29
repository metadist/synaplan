<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Run\ChatRunRecorder;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Iam\UserDeletionService;
use App\Service\Project\ProjectsConfig;
use App\Service\Run\RedisRunKeys;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Routing\RouteCollection;

/**
 * What a page that has a shared chat open is told between two loads (PJ13):
 * that something is new, and the answer somebody else is getting, word by
 * word. Only words that will stand in the chat, only for who may read it, and
 * only as long as they may.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatLiveTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    private const TRACK = 7100;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private ChatRunService $running;
    private User $ana;
    private User $ben;
    private User $cem;
    private Chat $chat;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, 'PROJECTS', 'ENABLED', '1');
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig($config, '', '1'));
        static::getContainer()->set(RedisRunKeys::class, new MemoryRunKeys(new MockClock()));
        $this->switchSharing();
        $this->running = $this->rememberRunningAnswers();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->cem = $this->newPerson('Cem Leser');
        $this->chat = $this->newChat($this->ana, $this->newProject($this->ana));
        $this->shareChat($this->chat, $this->ben);
        $this->shareChat($this->chat, $this->cem, 'read');
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public static function probedRoutes(RouteCollection $routes): array
    {
        return ['api_chats_live'];
    }

    // --- who reads along ---

    public function testEverybodyWhoReadsTheChatReadsAlongButTheOneWhoAsked(): void
    {
        [$question, $turn] = $this->answering($this->ben);
        $turn->record(['status' => 'data', 'chunk' => 'Two metres', 'seam' => null]);

        foreach ([$this->ana, $this->cem] as $reader) {
            self::assertSame([
                'turn' => $turn->getRunId(),
                'questionId' => $question->getId(),
                'messageId' => null,
                'replyTo' => (int) $this->ben->getId(),
                'mine' => false,
                'paused' => false,
                'from' => 0,
                'seq' => 1,
                'text' => 'Two metres',
            ], $this->answerFor($reader));
        }
        $own = $this->answerFor($this->ben);
        self::assertSame([$turn->getRunId(), true, 0, ''], [$own['turn'] ?? null, $own['mine'] ?? null, $own['seq'] ?? null, $own['text'] ?? null], 'he has his own stream');
    }

    public function testNobodyElseIsToldAnything(): void
    {
        [, $turn] = $this->answering($this->ben);
        $turn->record(['status' => 'data', 'chunk' => 'Two metres', 'seam' => null]);

        self::assertSame(404, $this->look($this->newPerson('Dana Fremd')), 'a stranger');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $this->path());
        self::assertResponseStatusCodeSame(401);
        self::assertSame(404, $this->look($this->ana, '/api/v1/chats/999999999/live'));

        // A public link shows the finished answer only.
        $this->em->find(Chat::class, $this->chat->getId())?->setShareToken('a-public-link')->setIsPublic(true);
        $this->em->flush();
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/chats/shared/a-public-link');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Two metres', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{0: \Closure(self): void, 1: int}>
     */
    public static function whatEndsReadingAlong(): iterable
    {
        yield 'the reader is removed' => [static fn (self $t) => $t->shareChat($t->chat, $t->cem, null), 404];
        yield 'the switch goes off' => [static fn (self $t) => $t->switchSharing(writingTogether: false), 404];
        yield 'all sharing goes off' => [static fn (self $t) => $t->switchSharing(sharing: false), 404];
        yield 'the person who asked is removed' => [static fn (self $t) => $t->shareChat($t->chat, $t->ben, null), 200];
        yield 'the person who asked may only read now' => [static fn (self $t) => $t->shareChat($t->chat, $t->ben, 'read'), 200];
        yield 'the chat leaves its project' => [static function (self $t): void {
            $t->chat->setProjectId(null);
            $t->em->flush();
        }, 200];
        yield 'the account of the person who asked is deleted' => [static function (self $t): void {
            static::getContainer()->get(UserDeletionService::class)->deleteUser($t->ben);
            $t->em->clear();
        }, 200];
    }

    /**
     * The reader already follows the answer when the right goes: the next
     * call has not one more word of it.
     *
     * @param \Closure(self): void $change
     */
    #[DataProvider('whatEndsReadingAlong')]
    public function testNotOneMoreWordAfterTheRightIsGone(\Closure $change, int $status): void
    {
        [, $turn] = $this->answering($this->ben);
        $turn->record(['status' => 'data', 'chunk' => 'Two ', 'seam' => null]);
        $seen = $this->answerFor($this->cem);
        self::assertSame('Two ', $seen['text'] ?? null);

        $change($this);
        $turn->record(['status' => 'data', 'chunk' => 'metres', 'seam' => null]);

        self::assertSame($status, $this->look($this->cem, $this->path($seen)));
        self::assertStringNotContainsString('metres', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->json()['answer'] ?? null);
    }

    /** What was begun alone may have read what is not for the others, and it is dropped when they come in. */
    public function testAnAnswerBegunAloneIsNotShown(): void
    {
        $this->shareChat($this->chat, $this->ben, null);
        [, $turn] = $this->answering($this->ana);
        $turn->record(['status' => 'data', 'chunk' => 'Your doctor wrote', 'seam' => null]);

        $this->shareChat($this->chat, $this->ben);

        self::assertNull($this->answerFor($this->ben));
        self::assertNull($this->answerFor($this->cem));
    }

    /** What a step looks for, and what went wrong in it, is for the person who asked. */
    public function testTheStepsOfARunningAnswerAreForThePersonWhoAsked(): void
    {
        [$question] = $this->answering($this->ana);
        $this->em->getConnection()->insert('BMESSAGE_TASKS', [
            'BMESSAGEID' => $question->getId(),
            'BNODEID' => 'n1',
            'BCAPABILITY' => 'web_search',
            'BSTATUS' => 'running',
            'BRESULTREF' => json_encode(['query' => 'clinic for Ana Keller'], \JSON_THROW_ON_ERROR),
        ]);

        self::assertSame($question->getId(), $this->list($this->ana, $this->chat)['inProgressTurn']['questionId'] ?? null);
        foreach ([$this->ben, $this->cem] as $reader) {
            self::assertArrayNotHasKey('inProgressTurn', $this->list($reader, $this->chat));
            self::assertStringNotContainsString('clinic', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testAChatOfOnePersonHasNothingLive(): void
    {
        $alone = $this->newChat($this->ana, null);
        $this->shareChat($alone, $this->cem, 'read');

        self::assertSame(404, $this->look($this->ana, '/api/v1/chats/'.$alone->getId().'/live'));
        self::assertSame(404, $this->look($this->cem, '/api/v1/chats/'.$alone->getId().'/live'));
        self::assertArrayNotHasKey('liveMark', $this->list($this->ana, $alone));
        self::assertSame(200, $this->look($this->ana));
        $mark = $this->json()['mark'] ?? '';
        self::assertSame($mark, $this->list($this->ana, $this->chat)['liveMark'] ?? null, 'also before the first message');

        $this->switchSharing(writingTogether: false);
        self::assertArrayNotHasKey('liveMark', $this->list($this->ana, $this->chat));
    }

    // --- what is passed on ---

    /**
     * Every kind of event a turn puts into its stream, with something in it
     * that is for the person who asked.
     *
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function whatIsNotForTheOthers(): iterable
    {
        foreach ([
            'run_started', 'started', 'preprocessing', 'classifying', 'classified', 'processing', 'analyzing', 'searching', 'search_complete',
            'memories_loaded', 'memory_suggestion', 'feedback_loaded', 'docs_loaded', 'thinking', 'reasoning', 'reasoning_complete', 'generating', 'generating_file',
            'file', 'links', 'audio', 'tts_generating', 'voice_reply_failed', 'perf', 'complete', 'error', 'message', 'message_waiting', 'chat_run',
            'plan', 'task_update', 'task_chunk', 'task_progress', 'task_file', 'approval_required', 'guest_remaining', 'an_event_of_tomorrow',
        ] as $status) {
            yield $status => [[
                'status' => $status, 'message' => 'zqsecret', 'chunk' => 'zqsecret', 'text' => 'zqsecret', 'error' => 'zqsecret', 'url' => 'zqsecret',
                'usage' => ['cost' => 'zqsecret'], 'metadata' => ['chunk' => 'zqsecret', 'tool' => 'zqsecret', 'cost' => 'zqsecret'],
            ]];
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    #[DataProvider('whatIsNotForTheOthers')]
    public function testOnlyTheWordsOfTheAnswerLeaveTheTurn(array $event): void
    {
        [, $turn] = $this->answering($this->ben);
        $turn->record(['status' => 'data', 'chunk' => 'Two ', 'seam' => null]);
        $turn->record($event);
        $turn->record(['status' => 'data', 'chunk' => 'metres.', 'seam' => null, 'usage' => 'zqsecret', 'metadata' => 'zqsecret']);

        $answer = $this->answerFor($this->cem);

        self::assertSame('Two metres.', $answer['text'] ?? null);
        self::assertStringNotContainsString('zqsecret', (string) $this->client->getResponse()->getContent());
        self::assertSame(['turn', 'questionId', 'messageId', 'replyTo', 'mine', 'paused', 'from', 'seq', 'text'], array_keys($answer));
    }

    /**
     * How the thinking of a model comes into the text of its answer.
     *
     * @return iterable<string, array{0: list<string>}>
     */
    public static function thinkingInTheText(): iterable
    {
        yield 'one block' => [['<think>zqsecret of Ben</think>', "\n\nTwo ", 'metres.']];
        yield 'word by word' => [['<think>', 'zqsecret', ' of Ben', '</think>', "\n\n", 'Two ', 'metres.']];
        yield 'a tag cut in two' => [['<thi', 'nk>zqsecret</th', 'ink>Two ', 'metres.']];
        yield 'in the middle' => [['Two ', '<think>zqsecret</think>metres.']];
        yield 'all at once' => [["<think>zqsecret</think>\n\nTwo metres."]];
    }

    /**
     * A page that asks after every piece has the same as one that asks once,
     * and wherever a call begins, the thinking is not in it.
     *
     * @param list<string> $pieces
     */
    #[DataProvider('thinkingInTheText')]
    public function testTheThinkingOfTheModelIsForThePersonWhoAsked(array $pieces): void
    {
        [, $turn] = $this->answering($this->ben);
        $read = '';
        $seen = null;
        foreach ($pieces as $piece) {
            $turn->record(['status' => 'data', 'chunk' => $piece, 'seam' => null]);
            $seen = $this->answerFor($this->cem, $seen);
            self::assertStringNotContainsString('zqsecret', (string) $this->client->getResponse()->getContent());
            $read .= $seen['text'] ?? '';
        }
        self::assertSame('Two metres.', $read);
        self::assertSame('Two metres.', $this->answerFor($this->ana)['text'] ?? null);
        foreach (array_keys($pieces) as $after) {
            $this->look($this->cem, $this->path(['turn' => $turn->getRunId(), 'seq' => $after]));
            self::assertStringNotContainsString('zqsecret', (string) $this->client->getResponse()->getContent());
        }

        $own = $this->running->describeActiveForChat((int) $this->chat->getId(), ChatRunService::ownerKeyForUser((int) $this->ben->getId()));
        self::assertSame(implode('', $pieces), $own['partialText'] ?? null, 'he gets his answer back as it was sent');
    }

    public function testAPageThatComesLaterOrComesBackHasTheWholeAnswerOnce(): void
    {
        [, $turn] = $this->answering($this->ben);
        self::assertSame('', $this->answerFor($this->cem)['text'] ?? null, 'before the first word the others know that he is being answered');
        $turn->record(['status' => 'data', 'chunk' => 'Two ', 'seam' => null]);
        $first = $this->answerFor($this->cem);
        $turn->record(['status' => 'thinking']);
        $turn->record(['status' => 'data', 'chunk' => 'metres ', 'seam' => null]);
        $turn->record(['status' => 'data', 'chunk' => 'ten.', 'seam' => null]);

        $next = $this->answerFor($this->cem, $first);
        self::assertSame([1, 4, 'metres ten.'], [$next['from'] ?? null, $next['seq'] ?? null, $next['text'] ?? null]);
        $nothing = $this->answerFor($this->cem, $next);
        self::assertSame([4, 4, ''], [$nothing['from'] ?? null, $nothing['seq'] ?? null, $nothing['text'] ?? null]);

        $whole = $this->answerFor($this->ana);
        self::assertSame([0, 'Two metres ten.'], [$whole['from'] ?? null, $whole['text'] ?? null], 'joined in the middle');
        $other = $this->answerFor($this->ana, ['turn' => 'another-turn', 'seq' => 3]);
        self::assertSame([0, 'Two metres ten.'], [$other['from'] ?? null, $other['text'] ?? null], 'what the page has is of another answer');
    }

    public function testTheAnswerEndsWithItsTurn(): void
    {
        [$question, $turn] = $this->answering($this->ben);
        $turn->record(['status' => 'data', 'chunk' => 'Two metres.', 'seam' => null]);
        self::assertNotNull($this->answerFor($this->cem));

        // The text is stored; only its voice is still being made.
        $reply = $this->said($this->chat, 'Two metres.', $this->ben, 'OUT', track: self::TRACK);
        self::assertNull($this->answerFor($this->cem), 'the words are in the chat, and would stand there twice');

        $this->em->remove($this->em->getReference(Message::class, (int) $reply->getId()));
        $this->em->find(Message::class, $question->getId())?->setStatus('complete');
        $this->em->flush();
        $turn->finish('error');
        self::assertNull($this->answerFor($this->cem));
    }

    /** "Continue response": the rest goes into the answer that is there. */
    public function testTheRestOfACutOffAnswerIsShownWithItsBeginning(): void
    {
        $this->said($this->chat, 'Tell me about the niche.', $this->ben, track: 6000);
        $cut = $this->said($this->chat, '<think>zqsecret</think>The niche is two met', $this->ben, 'OUT', track: 6000);
        [, $turn] = $this->answering($this->ben, continues: (int) $cut->getId());

        $before = $this->answerFor($this->cem);
        self::assertSame([null, $cut->getId(), 0, 'The niche is two met'], [$before['questionId'] ?? null, $before['messageId'] ?? null, $before['seq'] ?? null, $before['text'] ?? null]);

        $turn->record(['status' => 'data', 'chunk' => 'metres ', 'seam' => ['dropped' => 'met', 'space' => ' ']]);
        $first = $this->answerFor($this->cem, $before);
        self::assertSame([0, 'The niche is two metres '], [$first['from'] ?? null, $first['text'] ?? null]);
        $turn->record(['status' => 'data', 'chunk' => 'wide.', 'seam' => null]);
        self::assertSame('wide.', $this->answerFor($this->cem, $first)['text'] ?? null);
    }

    public function testARunInTheBackgroundIsReadAlongAsWell(): void
    {
        $question = $this->said($this->chat, 'Compare the offers.', $this->ben, track: self::TRACK);
        $reply = $this->said($this->chat, 'I will look at them.', $this->ben, 'OUT', track: self::TRACK)->setStatus('processing');
        $this->em->flush();
        $id = '01JD6Q3Z8Y9X7W6V5T4S300042';
        $run = new ChatRunState($id, (int) $this->ben->getId(), (int) $this->chat->getId(), (int) $question->getId(), 'test', 'test-model', 'en', '', [], 1);
        $run->shared = true;
        $run->replyMessageId = $reply->getId();
        static::getContainer()->get(ChatRunStore::class)->runs()->open($run);
        static::getContainer()->get(ChatRunRecords::class)->open($run, (int) $this->ben->getId(), 'job', null);
        static::getContainer()->get(ChatRunRecords::class)->sync($run);
        $events = static::getContainer()->get(ChatRunEvents::class);
        foreach (ChatRunEvents::NAMES as $name) {
            if (ChatRunEvents::TEXT !== $name) {
                $events->append($id, $name, ['text' => 'zqsecret', 'tool' => 'zqsecret', 'cost' => 'zqsecret']);
            }
        }
        $events->append($id, ChatRunEvents::TEXT, ['text' => "\n\nThe second"]);

        $seen = $this->answerFor($this->cem);
        self::assertSame([$id, $reply->getId(), (int) $this->ben->getId(), "I will look at them.\n\nThe second"], [$seen['turn'] ?? null, $seen['messageId'] ?? null, $seen['replyTo'] ?? null, $seen['text'] ?? null]);
        self::assertStringNotContainsString('zqsecret', (string) $this->client->getResponse()->getContent());
        $own = $this->answerFor($this->ben);
        self::assertSame([$id, true, ''], [$own['turn'] ?? null, $own['mine'] ?? null, $own['text'] ?? null], 'his own run has a card');

        $events->append($id, ChatRunEvents::TEXT, ['text' => ' is cheaper.']);
        self::assertSame(' is cheaper.', $this->answerFor($this->cem, $seen)['text'] ?? null);

        $paused = [$seen['paused']];
        $run->waitForMedia();
        static::getContainer()->get(ChatRunRecords::class)->sync($run);
        $paused[] = $this->look($this->cem) ? $this->json()['answer']['paused'] : null;
        $run->waitForQuestion();
        static::getContainer()->get(ChatRunRecords::class)->sync($run);
        $paused[] = $this->look($this->cem) ? $this->json()['answer']['paused'] : null;
        self::assertSame([false, false, true], $paused, 'it waits for him only once it asked him something, not while its film is made');

        $this->shareChat($this->chat, $this->ben, null);
        self::assertNull($this->answerFor($this->cem, $seen), 'the run ends at its next step');
    }

    public function testAPageLearnsWhatItsPersonMayDoNow(): void
    {
        $access = function (User $reader): ?string {
            $this->look($reader);

            return $this->json()['access'] ?? null;
        };
        self::assertSame(['owner', 'edit', 'read'], array_map($access, [$this->ana, $this->ben, $this->cem]));
        $this->said($this->chat, 'Hello.', $this->ben);
        $this->shareChat($this->chat, $this->ben, 'read');
        $this->shareChat($this->chat, $this->cem);
        self::assertSame(['owner', 'read', 'edit'], array_map($access, [$this->ana, $this->ben, $this->cem]));
        $this->shareChat($this->chat, $this->ben, null);
        self::assertNull($access($this->ben));
    }

    // --- that something is new ---

    public function testTheMarkChangesWithEverythingAPageShows(): void
    {
        $marks = [];
        $mark = function (string $what) use (&$marks): void {
            self::assertSame(200, $this->look($this->cem));
            $now = $this->json()['mark'];
            self::assertNotContains($now, $marks, $what);
            $marks[$what] = $now;
            $this->look($this->ana);
            self::assertSame($now, $this->json()['mark'], 'the same for everybody, and for the next call');
        };

        $mark('an empty chat');
        $id = $this->said($this->chat, 'How wide is it?', $this->ben)->getId();
        // Every look leaves the entities of the test behind, so each change starts from the row.
        $change = function (\Closure $to) use ($id): void {
            $message = $this->em->find(Message::class, $id);
            self::assertInstanceOf(Message::class, $message);
            $to($message);
            $this->em->flush();
        };
        $mark('a message');
        foreach (['waiting', 'processing', 'unanswered', 'cancelled'] as $status) {
            $change(static fn (Message $message) => $message->setStatus($status));
            $mark($status);
        }
        $change(static fn (Message $message) => $message->setText('Message deleted'));
        $mark('its text');
        $change(static fn (Message $message) => $message->setMeta('version_selected', '0'));
        $mark('the version that is shown');
        $change(static fn (Message $message) => $message->setMeta('version_selected', '1'));
        $mark('and the other one again');
    }

    // --- what the list says about a message ---

    public function testTheListSaysWhatBecameOfAMessage(): void
    {
        foreach (['complete', 'waiting', 'unanswered', 'cancelled'] as $at => $status) {
            $this->said($this->chat, $status, $this->ben, track: 800 + $at)->setStatus($status);
        }
        $this->em->flush();

        foreach ([$this->ana, $this->ben, $this->cem] as $reader) {
            self::assertSame(
                [[800, false, false, false], [801, true, false, false], [802, false, true, false], [803, false, false, true]],
                array_map(static fn (array $row): array => [$row['trackId'], $row['waiting'], $row['unanswered'], $row['stopped']], $this->list($reader, $this->chat)['messages']),
            );
        }
    }

    public function testTheOwnerIsNotNamedByTheirAddress(): void
    {
        $nameless = $this->newUser('ohne-namen');
        $chat = $this->newChat($nameless, $this->newProject($nameless));
        $this->shareChat($chat, $this->cem, 'read');
        $this->authenticateClient($this->client, $this->cem);
        $name = function () use ($chat): string {
            $this->client->request('GET', '/api/v1/chats/'.$chat->getId());

            return $this->json()['chat']['owner']['name'];
        };

        self::assertSame(strtok((string) $nameless->getMail(), '@'), $name());
        $this->switchSharing(writingTogether: false);
        self::assertSame($nameless->getMail(), $name(), 'as before while the switch is off');
    }

    // --- what the share dialog asks ---

    public function testTheShareDialogKnowsWhetherOthersCanWrite(): void
    {
        $writing = function (string $kind, string $resource): ?array {
            $this->authenticateClient($this->client, $this->ana);
            $this->client->request('GET', '/api/v1/shares?kind='.$kind.'&resource='.$resource);
            self::assertResponseIsSuccessful();

            return $this->json()['writing'];
        };
        $id = (string) $this->chat->getId();
        self::assertSame(['possible' => true, 'hasMessages' => false], $writing('conversation', $id));
        $this->said($this->chat, 'Hello.');
        self::assertSame(['possible' => true, 'hasMessages' => true], $writing('conversation', $id));
        self::assertSame(['possible' => false, 'hasMessages' => false], $writing('conversation', (string) $this->newChat($this->ana, null)->getId()));

        $this->switchSharing(writingTogether: false);
        self::assertNull($writing('conversation', $id));
    }

    /**
     * @return array{0: Message, 1: ChatRunRecorder}
     */
    private function answering(User $asker, ?int $continues = null): array
    {
        $question = $this->said($this->chat, 'How wide is the niche?', $asker, track: self::TRACK)->setStatus('processing');
        $this->em->flush();
        $turn = $this->running->begin(ChatRunService::ownerKeyForUser((int) $asker->getId()), (int) $this->chat->getId(), (string) self::TRACK, continuesMessageId: $continues);
        self::assertNotNull($turn);

        return [$question, $turn];
    }

    /**
     * @param array<string, mixed>|null $seen the answer as the page has it
     */
    private function path(?array $seen = null): string
    {
        return '/api/v1/chats/'.$this->chat->getId().'/live'.(null === $seen ? '' : '?'.http_build_query(['turn' => $seen['turn'], 'after' => $seen['seq']]));
    }

    private function look(User $reader, ?string $path = null): int
    {
        $this->authenticateClient($this->client, $reader);
        $this->client->request('GET', $path ?? $this->path());

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * @param array<string, mixed>|null $seen
     *
     * @return array<string, mixed>|null
     */
    private function answerFor(User $reader, ?array $seen = null): ?array
    {
        self::assertSame(200, $this->look($reader, $this->path($seen)));

        return $this->json()['answer'];
    }

    /**
     * @return array<string, mixed>
     */
    private function list(User $reader, Chat $chat): array
    {
        $this->look($reader, '/api/v1/chats/'.$chat->getId().'/messages');
        self::assertResponseIsSuccessful();

        return $this->json();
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
