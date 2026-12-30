<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\StreamAttachController;
use App\Controller\StreamController;
use App\Entity\ApiKey;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\GroupMember;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\Run;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\RunRepository;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Project\ProjectsConfig;
use App\Service\Research\Run\ResearchConfig;
use App\Service\Research\Run\ResearchStateStore;
use App\Service\Run\RedisRunKeys;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;

/**
 * A project chat several people write in, through the API (gate G38): what
 * somebody reaches with an id, a number or a right that is not theirs.
 * Ana owns the project and the chat, Ben may write in it. The model is
 * scripted; nothing leaves the machine.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatAccessTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    private const REFUSED = ['status' => 'error', 'error' => 'Chat not found or access denied'];

    /** A word that stands only in things that are nobody else's business. */
    private const PRIVATE_WORD = 'zqprivate';

    /** The version of the protocol a connected program speaks. */
    private const PROGRAM_PROTOCOL = '2025-11-25';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $ana;
    private User $ben;
    private Project $project;
    private Chat $chat;
    private int $track = 0;
    private int $calls = 0;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, 'PROJECTS', 'ENABLED', '1');
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig($config, '', '1'));
        $this->switchSharing();
        $this->scriptTheModel();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->project = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->project);
        // A stop flag outlives the test in the cache, so every run takes numbers of its own.
        $this->track = random_int(1_000_000_000, 9_000_000_000) * 100;
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    // --- reading on after the right is gone ---

    public function testARemovedPersonNoLongerFollowsAnAnswerInTheChat(): void
    {
        $running = $this->rememberRunningAnswers();
        $this->shareChat($this->chat, $this->ben);
        $answer = $running->begin('user:'.$this->ben->getId(), (int) $this->chat->getId(), '7');
        self::assertNotNull($answer);
        $attach = fn (): int => static::getContainer()->get(StreamAttachController::class)
            ->attach(new Request(['runId' => $answer->getRunId()]), $this->ben)->getStatusCode();
        self::assertSame(200, $attach(), 'while he may write he follows his answer');

        $this->shareChat($this->chat, $this->ben, null);

        self::assertContains($attach(), [403, 404], 'the chat refuses him now, and so must the answer that is written into it');
    }

    /** The run is his, but what it says and does is part of the chat. */
    public function testARemovedPersonReachesNoRunOfTheirOwnInTheChat(): void
    {
        static::getContainer()->set(RedisRunKeys::class, new MemoryRunKeys(new MockClock()));
        $this->shareChat($this->chat, $this->ben);
        $id = '01JD6Q3Z8Y9X7W6V5T4S300017';
        $run = new Run($id, Run::KIND_CHAT, (int) $this->ben->getId(), ChatRunRecords::ORIGIN, 'Compare the offers.', time());
        $run->setStartedBy((int) $this->ben->getId());
        $run->setChatId((int) $this->chat->getId());
        $run->progress(Run::STATUS_RUNNING, null, 1, 0, null, time());
        static::getContainer()->get(RunRepository::class)->save($run);
        $reached = function () use ($id): array {
            $codes = [];
            foreach (['', '/events', '/steps'] as $part) {
                $codes['GET '.$part] = $this->get($this->ben, '/api/v1/runs/'.$id.$part);
            }
            $codes['stop'] = $this->post($this->ben, '/api/v1/runs/'.$id.'/stop', []);
            $codes['answer'] = $this->post($this->ben, '/api/v1/runs/'.$id.'/answer', ['answers' => ['Blue']]);
            $codes['go on'] = $this->post($this->ben, '/api/v1/runs', ['continueFrom' => $id]);
            $this->get($this->ben, '/api/v1/runs?chatId='.$this->chat->getId());
            $codes['listed'] = \count(json_decode((string) $this->client->getResponse()->getContent(), true)['runs']);

            return $codes;
        };
        self::assertSame(['GET ' => 200, 'GET /events' => 200, 'GET /steps' => 200, 'stop' => 200, 'answer' => 409, 'go on' => 409, 'listed' => 1], $reached());

        $this->shareChat($this->chat, $this->ben, 'read');
        self::assertSame(200, $this->get($this->ben, '/api/v1/runs/'.$id.'/events'), 'who may read the chat reads on');
        $this->shareChat($this->chat, $this->ben, null);

        self::assertSame(['GET ' => 404, 'GET /events' => 404, 'GET /steps' => 404, 'stop' => 404, 'answer' => 404, 'go on' => 404, 'listed' => 0], $reached());
    }

    /** A file of their own stays theirs, whatever happens to the chat it was sent in. */
    public function testARemovedPersonStillOpensTheFileTheySent(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $file = $this->fileIn($this->chat, $this->ben);
        self::assertNotSame(403, $this->open($this->ben, $file->getFilePath()), 'as a member he opens it');

        $this->shareChat($this->chat, $this->ben, null);

        self::assertNotSame(403, $this->open($this->ben, $file->getFilePath()), 'it is his own file, and his file list still shows it');
    }

    public function testARemovedPersonDoesNotOpenTheFilesOfTheOthers(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $file = $this->fileIn($this->chat, $this->ana);
        self::assertNotSame(403, $this->open($this->ben, $file->getFilePath()));

        $this->shareChat($this->chat, $this->ben, null);

        self::assertSame(403, $this->open($this->ben, $file->getFilePath()));
    }

    /** The link of a file under a private message is no way around the chat it was not sent in. */
    public function testNobodyOpensAFileThatIsNotInTheSharedChat(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $hers = $this->fileIn($this->newChat($this->ana), $this->ana);
        $his = $this->fileIn($this->newChat($this->ben), $this->ben);

        self::assertSame(403, $this->open($this->ben, $hers->getFilePath()));
        self::assertSame(403, $this->open($this->ana, $his->getFilePath()));
    }

    // --- a group ---

    public function testSomebodyWhoLeavesTheGroupNoLongerReadsOrWrites(): void
    {
        $group = $this->newGroup($this->ben);
        $this->shareChat($this->chat, $group);
        self::assertSame('complete', $this->lastStatus($this->say($this->ben, $this->chat, 'How wide is the niche?')));

        $membership = $this->em->getRepository(GroupMember::class)->findOneBy(['groupId' => $group->getId(), 'userId' => $this->ben->getId()]);
        self::assertInstanceOf(GroupMember::class, $membership);
        $this->em->remove($membership);
        $this->em->flush();

        self::assertSame([self::REFUSED], $this->say($this->ben, $this->chat, 'And how high?'));
        self::assertContains($this->get($this->ben, '/api/v1/chats/'.$this->chat->getId().'/messages'), [403, 404]);
        self::assertContains($this->get($this->ben, '/api/v1/chats/'.$this->chat->getId().'/members'), [403, 404]);
    }

    public function testAGroupThatIsLoweredWritesNoMore(): void
    {
        $group = $this->newGroup($this->ben);
        $this->shareChat($this->chat, $group);
        $this->say($this->ben, $this->chat, 'How wide is the niche?');

        $this->shareChat($this->chat, $group, 'read');

        self::assertSame([self::REFUSED], $this->say($this->ben, $this->chat, 'And how high?'));
        self::assertSame(200, $this->get($this->ben, '/api/v1/chats/'.$this->chat->getId().'/messages'), 'he still reads');
    }

    // --- the project of the chat ---

    public function testComingBackIntoAProjectGivesNobodyTheRightAgain(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $path = '/api/v1/projects/'.$this->project->getUuid().'/chats/'.$this->chat->getId();
        $this->authenticateClient($this->client, $this->ana);
        $this->client->request('DELETE', $path);
        self::assertResponseIsSuccessful();
        $this->client->request('PUT', $path);
        self::assertResponseIsSuccessful();

        self::assertSame('use', $this->levelOf($this->chat, $this->ben));
        self::assertSame([self::REFUSED], $this->say($this->ben, $this->chat, 'How wide is the niche?'));
    }

    /** The project of somebody else takes no chat, also not from a member who may write in it. */
    public function testAMemberDoesNotMoveTheChat(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $his = $this->newProject($this->ben, 'Garden');

        $this->authenticateClient($this->client, $this->ben);
        $answers = [];
        foreach (['PUT' => $his, 'DELETE' => $this->project] as $method => $project) {
            $this->client->request($method, '/api/v1/projects/'.$project->getUuid().'/chats/'.$this->chat->getId());
            $answers[$method] = $this->client->getResponse()->getStatusCode();
        }

        self::assertSame(['PUT' => 404, 'DELETE' => 404], $answers);
        self::assertSame((int) $this->project->getId(), (int) $this->em->getConnection()->fetchOne('SELECT BPROJECTID FROM BCHATS WHERE BID = ?', [$this->chat->getId()]));
    }

    // --- giving the right on ---

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function levelsBelowOwner(): iterable
    {
        yield 'can write' => ['edit'];
        yield 'can use' => ['use'];
        yield 'can view' => ['read'];
    }

    #[DataProvider('levelsBelowOwner')]
    public function testOnlyTheOwnerDecidesWhoIsInTheChat(string $level): void
    {
        $this->shareChat($this->chat, $this->ben, $level);
        $cem = $this->newPerson('Cem Aksoy');
        $dora = $this->newPerson('Dora Lind');
        $this->shareChat($this->chat, $dora, 'read');
        $share = static fn (User $to, string $as): array => ['kind' => 'conversation', 'subjectType' => 'user', 'subjectId' => (int) $to->getId(), 'permission' => $as];
        $chat = ['resource' => (string) $this->chat->getId()];

        $answers = [
            'he lets somebody in' => $this->post($this->ben, '/api/v1/shares', $share($cem, 'read') + $chat),
            'he raises himself' => $this->post($this->ben, '/api/v1/shares', $share($this->ben, 'edit') + $chat),
            'he raises somebody else' => $this->post($this->ben, '/api/v1/shares', $share($dora, 'edit') + $chat),
            'he makes a public link' => $this->post($this->ben, '/api/v1/chats/'.$this->chat->getId().'/share', ['enable' => true]),
        ];
        $this->client->request('DELETE', '/api/v1/shares?'.http_build_query($share($dora, 'read') + $chat));
        $answers['he puts somebody out'] = $this->client->getResponse()->getStatusCode();

        self::assertSame([
            'he lets somebody in' => 403,
            'he raises himself' => 422,
            'he raises somebody else' => 422,
            'he makes a public link' => 404,
            'he puts somebody out' => 403,
        ], $answers);
        self::assertSame([$level, null, 'read'], [$this->levelOf($this->chat, $this->ben), $this->levelOf($this->chat, $cem), $this->levelOf($this->chat, $dora)]);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT BISPUBLIC FROM BCHATS WHERE BID = ?', [$this->chat->getId()]));
    }

    /** Whether a chat is in a project, and whether its owner may write together with others, is told to nobody who may not share it. */
    public function testARefusedShareTellsAStrangerNothingAboutTheChat(): void
    {
        $cem = $this->newPerson('Cem Aksoy');
        $plain = $this->newChat($this->ana);
        $answer = function (Chat $chat) use ($cem): array {
            $status = $this->post($cem, '/api/v1/shares', [
                'kind' => 'conversation', 'resource' => (string) $chat->getId(), 'subjectType' => 'user', 'subjectId' => (int) $this->ben->getId(), 'permission' => 'edit',
            ]);

            return [$status, $this->client->getResponse()->getContent()];
        };

        $asked = $answer($this->chat);
        self::assertSame([422, '{"error":"This item cannot be shared with \u0022edit\u0022."}'], $asked);
        self::assertSame($asked, $answer($plain));
        $this->switchSharing(writingTogether: false);
        self::assertSame($asked, $answer($this->chat));
    }

    /** Nobody but the owner manages a chat. */
    public function testThereIsNoLevelAboveTheRightToWrite(): void
    {
        $this->shareChat($this->chat, $this->ben);

        self::assertSame(422, $this->post($this->ana, '/api/v1/shares', [
            'kind' => 'conversation', 'resource' => (string) $this->chat->getId(), 'subjectType' => 'user', 'subjectId' => (int) $this->ben->getId(), 'permission' => 'manage',
        ]));
        self::assertSame('edit', $this->levelOf($this->chat, $this->ben));
    }

    // --- ids in the body of a message ---

    /**
     * Ids of the private things of one person in the message of the other: the
     * model sees nothing of them, and nothing of them is stored in the chat.
     */
    #[DataProvider('bothDirections')]
    public function testAnIdInAMessageOpensNothingOfTheOther(string $writer): void
    {
        $this->shareChat($this->chat, $this->ben);
        [$asks, $other] = 'the member' === $writer ? [$this->ben, $this->ana] : [$this->ana, $this->ben];
        $private = $this->newChat($other, 'the member' === $writer ? $this->project : null);
        $note = $this->said($private, self::PRIVATE_WORD.' note');
        $answer = $this->said($private, self::PRIVATE_WORD.' answer', direction: 'OUT');
        $file = $this->fileIn($private, $other, self::PRIVATE_WORD.'.pdf');
        $file->setFileText(self::PRIVATE_WORD.' file text');
        $this->em->flush();
        $this->asked = [];

        foreach ([
            ['fileIds' => [$file->getId()]],
            ['fileIds' => (string) $file->getId()],
            ['quotedMessageId' => $note->getId(), 'quotedText' => 'this'],
            ['quotedMessageId' => $answer->getId()],
            ['continueMessageId' => $answer->getId()],
            ['againOf' => $note->getId()],
            ['ragGroupKey' => $this->project->getGroupKey()],
            ['incognito' => true],
        ] as $more) {
            $this->say($asks, $this->chat, 'What does it say?', $more);
        }

        $stored = $this->em->getConnection()->fetchAllAssociative(
            'SELECT m.BTEXT, m.BFILETEXT, a.BFILEID, x.BMETAVALUE FROM BMESSAGES m
             LEFT JOIN BMESSAGE_FILE_ATTACHMENTS a ON a.BMESSAGEID = m.BID LEFT JOIN BMESSAGEMETA x ON x.BMESSAGEID = m.BID WHERE m.BCHATID = ?',
            [$this->chat->getId()],
        );
        self::assertStringNotContainsString(self::PRIVATE_WORD, (string) json_encode($stored));
        self::assertNotContains($file->getId(), array_map(\intval(...), array_column($stored, 'BFILEID')), 'the file is not in the shared chat');
        self::assertStringNotContainsString(self::PRIVATE_WORD, print_r(array_map(static fn (array $turn): array => ['text' => $turn['text'], 'options' => json_encode($turn['options'], \JSON_PARTIAL_OUTPUT_ON_ERROR)], $this->asked), true));
        self::assertSame([$other->getId(), 2], [
            (int) $this->em->getConnection()->fetchOne('SELECT BUSERID FROM BFILES WHERE BID = ?', [$file->getId()]),
            (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BMESSAGES WHERE BID IN (?, ?)', [$note->getId(), $answer->getId()]),
        ], 'the other person still has everything');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function bothDirections(): iterable
    {
        yield 'the member asks for things of the owner' => ['the member'];
        yield 'the owner asks for things of the member' => ['the owner'];
    }

    /**
     * @return iterable<string, array{0: \Closure(int): mixed}>
     */
    public static function waysToNameAChat(): iterable
    {
        yield 'a number' => [static fn (int $id): int => $id];
        yield 'a string' => [static fn (int $id): string => (string) $id];
        yield 'a string with a blank' => [static fn (int $id): string => ' '.$id];
        yield 'a string with a tail' => [static fn (int $id): string => $id.'abc'];
        yield 'a fraction' => [static fn (int $id): float => $id + 0.5];
        yield 'a list' => [static fn (int $id): array => [$id]];
        yield 'a leading zero' => [static fn (int $id): string => '0'.$id];
    }

    #[DataProvider('waysToNameAChat')]
    public function testAStrangerWritesInNoChatHoweverItIsNamed(\Closure $name): void
    {
        $this->shareChat($this->chat, $this->ben);
        $cem = $this->newPerson('Cem Aksoy');
        $this->said($this->chat, self::PRIVATE_WORD);
        foreach ([[], ['incognito' => true], ['chat_id' => $this->chat->getId()]] as $more) {
            $this->authenticateClient($this->client, $cem);
            (new \ReflectionProperty(StreamController::class, 'sseCaptureMode'))->setValue(static::getContainer()->get(StreamController::class), true);
            $this->client->request('POST', '/api/v1/messages/stream', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(
                $more + ['message' => 'Hello.', 'chatId' => $name((int) $this->chat->getId()), 'trackId' => ++$this->track],
                \JSON_THROW_ON_ERROR,
            ));
        }

        self::assertCount(1, $this->rows($this->chat), 'nothing new in the chat');
        self::assertStringNotContainsString(self::PRIVATE_WORD, (string) json_encode($this->asked, \JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    // --- the older ways to write ---

    /**
     * They write into no chat at all, so they are no way into this one.
     */
    #[DataProvider('olderWays')]
    public function testTheOlderWaysToWriteDoNotReachTheChat(string $path): void
    {
        $this->shareChat($this->chat, $this->ben);
        foreach ([$this->ben, $this->newPerson('Cem Aksoy'), $this->ana] as $person) {
            $this->post($person, $path, ['message' => 'Hello.', 'chatId' => $this->chat->getId(), 'chat_id' => $this->chat->getId(), 'trackId' => ++$this->track]);
        }

        self::assertSame([], $this->rows($this->chat));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function olderWays(): iterable
    {
        yield 'send' => ['/api/v1/messages/send'];
        yield 'enqueue' => ['/api/v1/messages/enqueue'];
    }

    public function testTheOlderWayToRepeatIsForTheirOwnMessagesOnly(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $hers = $this->said($this->chat, 'How wide is the niche?');
        $his = $this->said($this->chat, 'And how high?', $this->ben);
        $stranger = $this->newPerson('Cem Aksoy');

        foreach ([[$this->ben, $hers], [$this->ana, $his], [$stranger, $hers], [$stranger, $his]] as [$person, $message]) {
            self::assertNotSame(200, $this->post($person, '/api/v1/messages/again', ['originalMessageId' => $message->getId()]));
        }

        self::assertCount(2, $this->rows($this->chat));
        self::assertSame([], $this->asked);
    }

    // --- research ---

    /** docs/PROJECTS.md: no research runs while several people write in a chat, for the owner neither. */
    public function testNoResearchStartsInAChatSeveralPeopleWriteIn(): void
    {
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, ResearchConfig::GROUP, ResearchConfig::ENABLED, '1');
        $config->setValue(0, ResearchConfig::GROUP, ResearchConfig::MAX_ACTIVE_RUNS, '5');
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, 'How wide is the niche?', $this->ben);
        $ask = ['question' => 'What do niches cost?', 'depth' => 'quick', 'chat_id' => (int) $this->chat->getId()];

        self::assertSame(404, $this->post($this->ben, '/api/v1/research', $ask));
        self::assertSame(404, $this->post($this->newPerson('Cem Aksoy'), '/api/v1/research', $ask));
        $status = $this->post($this->ana, '/api/v1/research', $ask);
        if (503 === $status) {
            self::markTestSkipped('The research store did not answer.');
        }
        $started = json_decode((string) $this->client->getResponse()->getContent(), true);
        if (\is_array($started) && \is_string($started['id'] ?? null)) {
            static::getContainer()->get(ResearchStateStore::class)->deleteUser((int) $this->ana->getId());
        }

        self::assertSame(400, $status, 'her research would put its report under the messages of everybody');
        self::assertStringContainsString('Several people write in this chat', (string) $this->client->getResponse()->getContent());
    }

    // --- without a session ---

    public function testNobodyWithoutAnAccountReadsOrWrites(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $message = $this->said($this->chat, self::PRIVATE_WORD, $this->ben);
        $this->client->getCookieJar()->clear();
        $id = $this->chat->getId();

        foreach ([
            ['GET', '/api/v1/chats/'.$id], ['GET', '/api/v1/chats/'.$id.'/messages'], ['GET', '/api/v1/chats/'.$id.'/members'], ['GET', '/api/v1/chats/'.$id.'/files'],
            ['GET', '/api/v1/messages/'.$message->getId()], ['GET', '/api/v1/messages/'.$message->getId().'/status'], ['GET', '/api/v1/messages/history'],
            ['GET', '/api/v1/runs?chatId='.$id], ['POST', '/api/v1/messages/stop-stream'], ['POST', '/api/v1/messages/save-cancelled'], ['POST', '/api/v1/messages/again'],
            ['POST', '/api/v1/chats/'.$id.'/continue'], ['PATCH', '/api/v1/chats/'.$id], ['DELETE', '/api/v1/chats/'.$id],
        ] as [$method, $path]) {
            $this->client->request($method, $path, server: ['CONTENT_TYPE' => 'application/json'], content: 'GET' === $method ? null : (string) json_encode([
                'chatId' => $id, 'trackId' => (string) $message->getTrackingId(), 'originalMessageId' => $message->getId(), 'content' => 'x', 'title' => 'x',
            ]));
            self::assertSame(401, $this->client->getResponse()->getStatusCode(), $method.' '.$path);
            self::assertStringNotContainsString(self::PRIVATE_WORD, (string) $this->client->getResponse()->getContent());
        }

        (new \ReflectionProperty(StreamController::class, 'sseCaptureMode'))->setValue(static::getContainer()->get(StreamController::class), true);
        foreach ([[], ['HTTP_X_WIDGET_ID' => 'w-1', 'HTTP_X_WIDGET_SESSION' => 's-1']] as $headers) {
            $this->client->request('POST', '/api/v1/messages/stream', server: ['CONTENT_TYPE' => 'application/json'] + $headers, content: (string) json_encode([
                'message' => 'Hello.', 'chatId' => $id, 'trackId' => ++$this->track, 'guestSession' => 'g-1', 'guestSessionId' => 'g-1',
            ]));
        }
        self::assertCount(1, $this->rows($this->chat));
        self::assertSame([], $this->asked);
    }

    /** A key acts as its person: it writes while that person may, and no longer. */
    public function testAKeyOfARemovedPersonOpensNothing(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, self::PRIVATE_WORD);
        $plain = $this->newKey($this->ben);
        $path = '/api/v1/chats/'.$this->chat->getId().'/messages';
        $this->client->request('GET', $path, server: ['HTTP_X_API_KEY' => $plain]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'the key works, so the refusal below says something');

        $this->shareChat($this->chat, $this->ben, null);

        $this->client->request('GET', $path, server: ['HTTP_X_API_KEY' => $plain]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
        self::assertStringNotContainsString(self::PRIVATE_WORD, (string) $this->client->getResponse()->getContent());
        (new \ReflectionProperty(StreamController::class, 'sseCaptureMode'))->setValue(static::getContainer()->get(StreamController::class), true);
        $this->client->request('POST', '/api/v1/messages/stream', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => $plain], content: (string) json_encode([
            'message' => 'Hello.', 'chatId' => $this->chat->getId(), 'trackId' => ++$this->track,
        ]));
        self::assertCount(1, $this->rows($this->chat));
        self::assertSame([], $this->asked);
    }

    /** A program Ben connected acts for him alone: the chat and the file it names belong to Ana. */
    public function testAProgramOfAMemberReachesNothingOfTheOwner(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, self::PRIVATE_WORD);
        $file = $this->fileIn($this->chat, $this->ana);
        $file->setFileText(self::PRIVATE_WORD);
        $own = $this->newChat($this->ben);
        $this->said($own, 'What Ben asked alone.');
        $this->em->flush();
        $before = $this->rows($this->chat);
        $key = $this->newKey($this->ben);
        $program = ['name' => 'a-program', 'version' => '1.0.0'];
        $this->callProgram($key, null, 'initialize', ['protocolVersion' => self::PROGRAM_PROTOCOL, 'capabilities' => new \stdClass(), 'clientInfo' => $program]);
        $session = (string) $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $tool = fn (string $name, array $arguments): string => $this->callProgram($key, $session, 'tools/call', ['name' => $name, 'arguments' => $arguments]);
        self::assertStringContainsString('What Ben asked alone.', $tool('get_messages', ['chat_id' => $own->getId()]), 'the program works, so the silence below says something');

        $answers = $tool('get_messages', ['chat_id' => $this->chat->getId()])
            .$tool('synaplan_chat', ['message' => 'Hello from outside.', 'chat_id' => $this->chat->getId()])
            .$tool('list_chats', [])
            .$this->callProgram($key, $session, 'resources/read', ['uri' => 'synaplan://file/'.$file->getId()]);

        self::assertStringNotContainsString(self::PRIVATE_WORD, $answers);
        self::assertStringNotContainsString('"chat_id":'.$this->chat->getId(), str_replace(['\\', ' '], '', $answers));
        self::assertSame($before, $this->rows($this->chat));
    }

    // --- helpers ---

    private function newKey(User $owner): string
    {
        $plain = 'sk_'.bin2hex(random_bytes(16));
        $this->em->persist((new ApiKey())->setOwner($owner)->setKey($plain)->setStatus('active')->setName('A program')->setScopes(['*']));
        $this->em->flush();
        $this->client->getCookieJar()->clear();

        return $plain;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function callProgram(string $key, ?string $session, string $method, array $params): string
    {
        $this->client->request('POST', '/mcp', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => self::PROGRAM_PROTOCOL,
            'HTTP_X_API_KEY' => $key,
        ] + (null === $session ? [] : ['HTTP_MCP_SESSION_ID' => $session]), content: json_encode([
            'jsonrpc' => '2.0', 'id' => ++$this->calls, 'method' => $method, 'params' => $params,
        ], \JSON_THROW_ON_ERROR));

        return (string) $this->client->getInternalResponse()->getContent();
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return list<array<string, mixed>>
     */
    private function say(User $who, Chat $chat, string $text, array $more = []): array
    {
        $this->authenticateClient($this->client, $who);
        // The frames go into the response instead of the test's output.
        (new \ReflectionProperty(StreamController::class, 'sseCaptureMode'))->setValue(static::getContainer()->get(StreamController::class), true);
        $this->client->request('POST', '/api/v1/messages/stream', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(
            $more + ['message' => $text, 'chatId' => $chat->getId(), 'trackId' => ++$this->track, 'asksAi' => '1'],
            \JSON_THROW_ON_ERROR,
        ));

        return self::events((string) $this->client->getInternalResponse()->getContent());
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function lastStatus(array $events): mixed
    {
        return ([] === $events ? [] : $events[array_key_last($events)])['status'] ?? null;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(User $who, string $path, array $body): int
    {
        $this->authenticateClient($this->client, $who);
        $this->client->request('POST', $path, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, \JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    private function get(User $who, string $path): int
    {
        $this->authenticateClient($this->client, $who);
        $this->client->request('GET', $path);

        return $this->client->getResponse()->getStatusCode();
    }

    /** What a file answers by its path. There is no file on the disk, so whoever may open it gets a 404 and nobody a content. */
    private function open(User $who, string $path): int
    {
        return $this->get($who, '/api/v1/files/uploads/'.$path);
    }

    /** A file under a message of its owner in the chat. */
    private function fileIn(Chat $chat, User $owner, string $name = 'offer.pdf'): File
    {
        $file = (new File())
            ->setUserId((int) $owner->getId())
            ->setFileName($name)
            ->setFilePath('shared-chat/'.uniqid('', true).'.pdf')
            ->setFileType('pdf')
            ->setFileSize(1)
            ->setFileMime('application/pdf')
            ->setStatus('processed');
        $this->em->persist($file);
        $this->said($chat, 'Here it is.', $chat->getUserId() === $owner->getId() ? null : $owner)->addFile($file);
        $this->em->flush();

        return $file;
    }
}
