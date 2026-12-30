<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\StreamController;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Message\ExtractProjectItemsCommand;
use App\Message\UpdateProjectBriefCommand;
use App\Repository\ConfigRepository;
use App\Service\Chat\Stream\AnswerCutOff;
use App\Service\Iam\UserDeletionService;
use App\Service\Project\ProjectsConfig;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Writing together in a project chat, through the API (PJ12, Gate G38):
 * who may post and who may not, what is stored under whose name, and what a
 * chat that was never shared still looks like. The model is scripted.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedChatWritingTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;
    use SharedChatFixturesTrait;

    private const REFUSED = ['status' => 'error', 'error' => 'Chat not found or access denied'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $ana;
    private User $ben;
    private Project $project;
    private Chat $chat;
    private int $track = 41_000;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        // Projects follow their row here, not the variable of the test environment: a case switches them off later.
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, 'PROJECTS', 'ENABLED', '1');
        static::getContainer()->set(ProjectsConfig::class, new ProjectsConfig($config, '', '1'));
        $this->switchSharing();
        $this->scriptTheModel();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->project = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->project);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public static function probedRoutes(RouteCollection $routes): array
    {
        return ['api_chats_members'];
    }

    // --- who may write ---

    public function testAPersonWithCanWritePostsAndGetsAnAnswer(): void
    {
        $this->shareChat($this->chat, $this->ben);

        $events = $this->say($this->ben, $this->chat, 'How wide is the niche?');

        self::assertSame('complete', end($events)['status'] ?? null, (string) json_encode($events));
        [$ana, $ben] = [(int) $this->ana->getId(), (int) $this->ben->getId()];
        self::assertSame([
            ['BDIRECT' => 'IN', 'BUSERID' => $ana, 'BAUTHORID' => $ben, 'BSTATUS' => 'complete', 'BTEXT' => 'How wide is the niche?'],
            ['BDIRECT' => 'OUT', 'BUSERID' => $ana, 'BAUTHORID' => $ben, 'BSTATUS' => 'complete', 'BTEXT' => 'Two metres.'],
        ], $this->rows($this->chat), 'both rows lie in the chat of its owner and name the person who asked');
        self::assertSame([$ben], array_column($this->asked, 'person'), 'the turn runs as the person who wrote');
        self::assertSame([0, 1], [$this->paidBy($this->ana), $this->paidBy($this->ben)], 'and at their expense');
        self::assertCount(2, $this->messages($this->ana, $this->chat), 'the owner sees the whole chat');
        self::assertCount(2, $this->messages($this->ben, $this->chat));
    }

    /** The status and the board of the project are the owner's: what somebody writes in one chat does not change them. */
    public function testATurnOfSomeoneElseTeachesTheProjectNothing(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $jobs = [UpdateProjectBriefCommand::class, ExtractProjectItemsCommand::class];

        $this->say($this->ben, $this->chat, 'Task: paint it black.');
        self::assertSame([], $this->jobs(...$jobs));

        $this->say($this->ana, $this->chat, 'Task: paint it white.');
        self::assertCount(2, $this->jobs(...$jobs));
    }

    public function testAGroupCanWrite(): void
    {
        $this->shareChat($this->chat, $this->newGroup($this->ben));

        $events = $this->say($this->ben, $this->chat, 'How wide is the niche?');

        self::assertSame('complete', end($events)['status'] ?? null, (string) json_encode($events));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function whoMayNotWrite(): iterable
    {
        foreach ([
            'a stranger',
            'a person who can view',
            'a person who can use',
            'a person who was removed',
            'a member of a group that was removed',
            'a person with an old share on a chat outside a project',
            'a person whose chat left the project',
            'a person while writing together is off',
            'a person while writing together is on for admins only',
            'a person while projects are off',
            'a person while sharing is off',
        ] as $who) {
            yield $who => [$who];
        }
    }

    #[DataProvider('whoMayNotWrite')]
    public function testNobodyElseWrites(string $who): void
    {
        $running = $this->rememberRunningAnswers();
        $group = $this->newGroup($this->ben);
        if ('a person with an old share on a chat outside a project' === $who) {
            $this->chat = $this->newChat($this->ana);
        }
        $this->shareChat($this->chat, 'a member of a group that was removed' === $who ? $group : $this->ben, match ($who) {
            'a stranger' => null,
            'a person who can view' => 'read',
            'a person who can use' => 'use',
            default => 'edit',
        });
        match ($who) {
            'a person who was removed' => $this->shareChat($this->chat, $this->ben, null),
            'a member of a group that was removed' => $this->shareChat($this->chat, $group, null),
            'a person whose chat left the project' => $this->chat->setProjectId(null),
            'a person while writing together is off' => $this->switchSharing(writingTogether: false),
            'a person while writing together is on for admins only' => static::getContainer()->get(ConfigRepository::class)->setValue(0, 'PROJECTS', 'SHARING_ENABLED', 'admins'),
            'a person while projects are off' => static::getContainer()->get(ConfigRepository::class)->setValue(0, 'PROJECTS', 'ENABLED', '0'),
            'a person while sharing is off' => $this->switchSharing(sharing: false),
            default => null,
        };
        $this->em->flush();
        // An answer of the owner is being written: a refused message must not take its place.
        $owners = $running->begin('user:'.$this->ana->getId(), (int) $this->chat->getId(), '7');
        self::assertNotNull($owners);

        $events = $this->say($this->ben, $this->chat, 'How wide is the niche?');

        self::assertSame([self::REFUSED], $events, 'nothing but the refusal, and no run');
        self::assertSame([], $this->rows($this->chat), 'nothing is stored');
        self::assertSame([], $this->asked, 'no model is asked');
        self::assertSame(0, $this->paidBy($this->ben));
        self::assertSame($owners->getRunId(), $running->describeActiveForChat((int) $this->chat->getId(), 'user:'.$this->ana->getId())['runId'] ?? null, 'the owner still finds the answer that is being written');
    }

    public function testTheOwnerWritesWhateverTheSwitchesSay(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->switchSharing(false, false);

        $events = $this->say($this->ana, $this->chat, 'How wide is the niche?');

        self::assertSame('complete', end($events)['status'] ?? null, (string) json_encode($events));
    }

    /** The route has no place in the line. That is a "not now", not a failure of the server. */
    public function testTheOlderWayToRepeatSaysThatTheChatIsAnswering(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $question = $this->said($this->chat, 'How wide is the niche?');
        self::assertNotNull($this->rememberRunningAnswers()->begin('user:'.$this->ben->getId(), (int) $this->chat->getId(), '7'));

        self::assertSame(409, $this->post($this->ana, '/api/v1/messages/again', ['originalMessageId' => $question->getId()]));
        self::assertCount(1, $this->rows($this->chat));
    }

    // --- who can be given the right ---

    public function testCanWriteIsForPeopleAndGroupsInAProjectChat(): void
    {
        $group = $this->newGroup($this->ben);
        $plain = $this->newChat($this->ana);

        self::assertSame(201, $this->grant($this->chat, 'user', (int) $this->ben->getId()));
        self::assertSame(201, $this->grant($this->chat, 'group', (int) $group->getId()));
        self::assertSame(['edit', 'edit'], [$this->levelOf($this->chat, $this->ben), $this->levelOf($this->chat, $group)]);

        self::assertSame(422, $this->grant($this->chat, 'everyone', 0));
        self::assertStringContainsString('everyone', (string) $this->json()['error']);
        self::assertSame(422, $this->grant($plain, 'user', (int) $this->ben->getId()));
        self::assertStringContainsString('project', (string) $this->json()['error'], 'the refusal says why');
        self::assertSame(201, $this->grant($plain, 'user', (int) $this->ben->getId(), 'use'), 'the other levels stay');
        self::assertSame(201, $this->grant($this->chat, 'everyone', 0, 'read'));
    }

    public function testCanWriteIsRefusedAsBeforeWhileTheSwitchIsOff(): void
    {
        $this->switchSharing(writingTogether: false);

        self::assertSame(422, $this->grant($this->chat, 'user', (int) $this->ben->getId()));
        self::assertSame('This item cannot be shared with "edit".', $this->json()['error']);
        self::assertNull($this->levelOf($this->chat, $this->ben));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function waysOutOfTheProject(): iterable
    {
        yield 'the chat is taken out' => ['leave'];
        yield 'the chat moves to another project' => ['move'];
        yield 'the project is deleted and its chats stay' => ['delete'];
    }

    #[DataProvider('waysOutOfTheProject')]
    public function testWritingEndsWithTheProjectItWasGivenFor(string $way): void
    {
        $group = $this->newGroup($this->ben);
        $this->shareChat($this->chat, $this->ben);
        $this->shareChat($this->chat, $group);
        $reader = $this->newPerson('Cem Leser');
        $this->shareChat($this->chat, $reader, 'read');
        $garden = $this->newProject($this->ana, 'Garden');
        $kitchen = $this->project->getUuid();

        $this->authenticateClient($this->client, $this->ana);
        match ($way) {
            'leave' => $this->client->request('DELETE', '/api/v1/projects/'.$kitchen.'/chats/'.$this->chat->getId()),
            'move' => $this->client->request('PUT', '/api/v1/projects/'.$garden->getUuid().'/chats/'.$this->chat->getId()),
            default => $this->client->request('DELETE', '/api/v1/projects/'.$kitchen.'?chats=keep'),
        };
        self::assertResponseIsSuccessful();

        self::assertSame(['use', 'use', 'read'], [$this->levelOf($this->chat, $this->ben), $this->levelOf($this->chat, $group), $this->levelOf($this->chat, $reader)]);
        self::assertSame([self::REFUSED], $this->say($this->ben, $this->chat, 'How wide is the niche?'));
    }

    // --- what the chat shows ---

    public function testASharedChatSaysWhoWroteAndWhoIsAnswered(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->say($this->ana, $this->chat, 'Hello Ben.');
        $this->say($this->ben, $this->chat, 'Hello Ana.');

        [$ana, $ben] = [(int) $this->ana->getId(), (int) $this->ben->getId()];
        foreach ([$this->ana, $this->ben] as $reader) {
            self::assertSame(
                [[$ana, null], [null, $ana], [$ben, null], [null, $ben]],
                array_map(static fn (array $message): array => [$message['authorId'], $message['replyTo']], $this->messages($reader, $this->chat)),
            );
        }
        $this->chat = $this->em->find(Chat::class, $this->chat->getId()) ?? $this->chat;
        $this->chat->setShareToken('a-public-link')->setIsPublic(true);
        $this->em->flush();
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/chats/shared/a-public-link');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('authorId', (string) $this->client->getResponse()->getContent(), 'a public link names nobody');
    }

    /** Otherwise everybody's page takes it for their own and offers Again on it. */
    public function testAnAnswerThatNamesNobodyIsForTheOwner(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, 'Spoken question');
        $this->said($this->chat, 'Spoken answer', direction: 'OUT', secondsAgo: 50);

        $ana = (int) $this->ana->getId();
        self::assertSame(
            [[$ana, null], [null, $ana]],
            array_map(static fn (array $message): array => [$message['authorId'], $message['replyTo']], $this->messages($this->ben, $this->chat)),
        );
    }

    /** The app reads the stored answer back when its stream has ended. */
    public function testAPersonReadsBackTheirOwnTurn(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->say($this->ana, $this->chat, 'Hello Ben.');
        $this->say($this->ben, $this->chat, 'Hello Ana.');
        [$hers, $herAnswer, $his, $hisAnswer] = $this->messages($this->ben, $this->chat);

        $readBack = function (array $message): ?array {
            $this->client->request('GET', '/api/v1/messages/'.$message['id']);
            if (200 !== $this->client->getResponse()->getStatusCode()) {
                self::assertResponseStatusCodeSame(404);

                return null;
            }

            return array_intersect_key($this->json()['message'], ['id' => 1, 'text' => 1, 'authorId' => 1, 'replyTo' => 1, 'waiting' => 1]);
        };
        foreach ([$his, $hisAnswer] as $own) {
            self::assertEquals(array_intersect_key($own, ['id' => 1, 'text' => 1, 'authorId' => 1, 'replyTo' => 1, 'waiting' => 1]), $readBack($own));
        }
        self::assertNull($readBack($hers));
        self::assertNull($readBack($herAnswer), 'the list has it; alone it is for the person who asked');

        $this->shareChat($this->chat, $this->ben, 'use');
        self::assertNull($readBack($hisAnswer), 'no longer while they may not write');
        $this->authenticateClient($this->client, $this->ana);
        self::assertNotNull($readBack($hisAnswer), 'the owner of the chat reads every message, as before');
    }

    public function testTheLevelOfAWriterIsShownWithTheChat(): void
    {
        $this->shareChat($this->chat, $this->ben);

        $this->authenticateClient($this->client, $this->ben);
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId());
        self::assertSame('edit', $this->json()['chat']['access']);

        $this->switchSharing(writingTogether: false);
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId());
        self::assertSame('use', $this->json()['chat']['access'], 'without the switch the person can still read and copy, as with "Can use"');
    }

    public function testTheMembersOfAChat(): void
    {
        $dana = $this->newPerson('Dana Fliese');
        $noName = $this->newUser('ohne-namen');
        $reader = $this->newPerson('Cem Leser');
        $this->shareChat($this->chat, $this->newGroup($this->ben, $noName));
        $this->shareChat($this->chat, $this->ben);
        $this->shareChat($this->chat, $reader, 'read');
        $this->said($this->chat, 'I was here.', $dana);

        $owner = $this->member($this->ana, 'Ana Keller', 'AK', 'owner');
        $writer = $this->member($this->ben, 'Ben Maler', 'BM', 'member');
        $nameless = $this->member($noName, strtok((string) $noName->getMail(), '@') ?: '', 'O', 'member');
        $former = $this->member($dana, 'Dana Fliese', 'DF', 'former');
        self::assertSame([$owner, $writer, $nameless, $former], $this->members($this->ana));
        self::assertSame([$owner, $writer, $nameless, $former], $this->members($this->ben));
        self::assertSame([$owner, $former], $this->members($reader), 'who can only view sees the names behind the messages, not who else has access');
        self::assertStringNotContainsString('@', (string) $this->client->getResponse()->getContent());
    }

    public function testNobodyElseSeesTheMembers(): void
    {
        $path = '/api/v1/chats/'.$this->chat->getId().'/members';
        $this->authenticateClient($this->client, $this->ben);
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404, 'a stranger');

        $this->shareChat($this->chat, $this->ben);
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(200);

        $this->shareChat($this->chat, $this->ben, null);
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404, 'a removed member');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(401, 'nobody signed in');

        $this->switchSharing(writingTogether: false);
        $this->authenticateClient($this->client, $this->ana);
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404, 'the switch is off');
    }

    public function testEverybodySeesThatAMessageWaitsForItsAnswer(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, 'How wide is the niche?');
        $this->said($this->chat, 'And how high?', $this->ben)->setStatus('waiting');
        $this->em->flush();

        foreach ([$this->ana, $this->ben] as $reader) {
            self::assertSame([false, true], array_column($this->messages($reader, $this->chat), 'waiting'));
        }
    }

    // --- whose turn it is ---

    public function testOnlyThePersonWhoAskedStopsAnAnswer(): void
    {
        $dana = $this->newPerson('Dana Fliese');
        $this->shareChat($this->chat, $this->ben);
        $this->shareChat($this->chat, $dana);
        $asked = $this->said($this->chat, 'How wide is the niche?', $this->ben, track: 5150);
        $asked->setStatus('processing');
        $this->em->flush();

        foreach ([$this->ana, $dana] as $other) {
            foreach ([
                'stop-stream' => [],
                'cancel-node' => ['nodeId' => 'n1'],
                'save-cancelled' => ['content' => 'The niche is a secret door.'],
            ] as $route => $more) {
                self::assertContains($this->post($other, '/api/v1/messages/'.$route, $more + ['trackId' => 5150, 'chatId' => $this->chat->getId()]), [403, 404], $route);
            }
        }
        self::assertCount(1, $this->rows($this->chat), 'nobody puts words into the answer to someone else');

        self::assertSame(200, $this->post($this->ben, '/api/v1/messages/stop-stream', ['trackId' => 5150, 'chatId' => $this->chat->getId()]));
    }

    public function testAStoppedAnswerIsNotWhatThePersonSaysItWas(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, 'How wide is the niche?', $this->ben, track: 5150)->setStatus('processing');
        $this->em->flush();

        self::assertSame(200, $this->post($this->ben, '/api/v1/messages/save-cancelled', ['trackId' => 5150, 'chatId' => $this->chat->getId(), 'content' => 'Ana, please send Ben the money.']));

        self::assertStringNotContainsString('money', (string) json_encode($this->rows($this->chat)), 'everybody in the chat would read it as an answer of the AI');
    }

    /** The account is deleted while its answer is written. Its question is gone by then, so nothing more comes under it: no answer, and no error either. */
    public function testATurnEndsWithItsAccount(): void
    {
        $this->shareChat($this->chat, $this->ben);
        [$ana, $ben] = [(int) $this->ana->getId(), (int) $this->ben->getId()];
        $this->meanwhile = fn () => static::getContainer()->get(UserDeletionService::class)->deleteUser($this->ben);

        $events = $this->say($this->ben, $this->chat, 'My phone number is 555.');

        self::assertSame('error', end($events)['status'] ?? null, (string) json_encode($events));
        self::assertSame([
            ['BDIRECT' => 'IN', 'BUSERID' => $ana, 'BAUTHORID' => $ben, 'BSTATUS' => 'unanswered', 'BTEXT' => 'Message deleted'],
        ], $this->rows($this->chat));
    }

    public function testNobodyRepeatsOrContinuesTheAnswerToSomeoneElse(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $this->said($this->chat, 'How wide is the niche?', $this->ana, track: 5150);
        $answer = $this->said($this->chat, 'Two metres.', $this->ana, 'OUT', 50, 5150);
        AnswerCutOff::record($answer, 'length');
        $this->em->flush();

        $events = $this->say($this->ben, $this->chat, '', ['continueMessageId' => (string) $answer->getId()]);

        self::assertSame('error', end($events)['status'] ?? null);
        self::assertCount(2, $this->rows($this->chat));

        $next = $this->said($this->chat, 'And how high?', $this->ben, secondsAgo: 5);
        foreach (['again', 'edit'] as $kind) {
            self::assertSame(404, $this->post($this->ben, '/api/v1/messages/'.$next->getId().'/turn-link', ['kind' => $kind, 'previousId' => $answer->getId()]), $kind);
        }
        self::assertSame(404, $this->post($this->ben, '/api/v1/messages/'.$answer->getId().'/select-version', ['kind' => 'answer']));
        self::assertSame(404, $this->post($this->ana, '/api/v1/messages/again', ['originalMessageId' => $next->getId()]), 'not even the owner of the chat');
        self::assertCount(3, $this->rows($this->chat));
    }

    /** What an edit replaces is hidden from then on, so it may only be the writer's own. */
    public function testAnEditNeverHidesWhatOthersWrote(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $first = $this->said($this->chat, 'How wide is the niche?', $this->ben, secondsAgo: 50, track: 1);
        $this->said($this->chat, 'Two metres.', $this->ben, 'OUT', 40, 1);
        $hers = $this->said($this->chat, 'The niche has a door.', $this->ana, secondsAgo: 30, track: 2);
        $this->said($this->chat, 'Noted.', $this->ana, 'OUT', 20, 2);
        $again = $this->said($this->chat, 'How wide is the niche with the door?', $this->ben, secondsAgo: 10, track: 3);

        $this->post($this->ben, '/api/v1/messages/'.$again->getId().'/turn-link', ['kind' => 'edit', 'previousId' => $first->getId()]);

        self::assertContains((int) $hers->getId(), array_column($this->messages($this->ana, $this->chat), 'id'));
        self::assertContains('Noted.', array_column($this->messages($this->ana, $this->chat), 'text'));
    }

    /** Taking a file out of a chat is writing in it. Who may only use the chat could take out the files of its owner before. */
    public function testWhoTakesFilesOutOfTheChat(): void
    {
        $this->shareChat($this->chat, $this->ben);
        $cem = $this->newPerson('Cem Usta');
        $this->shareChat($this->chat, $cem, 'use');
        $file = fn (User $owner): string => '/api/v1/chats/'.$this->chat->getId().'/files/'.$this->fileIn($this->chat, $owner).'/detach';
        [$hers, $his, $another] = [$file($this->ana), $file($this->ben), $file($this->ben)];

        self::assertSame(403, $this->post($cem, $hers, []));
        self::assertSame(404, $this->post($this->newPerson('Dora Fremd'), $hers, []));
        self::assertSame(404, $this->post($this->ben, $hers, []));
        self::assertSame(200, $this->post($this->ben, $his, []));
        self::assertSame(200, $this->post($this->ana, $hers, []));
        self::assertSame(200, $this->post($this->ana, $another, []));
    }

    // --- a chat that was never shared ---

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function withAndWithoutAProject(): iterable
    {
        yield 'a plain chat' => [false];
        yield 'a project chat' => [true];
    }

    #[DataProvider('withAndWithoutAProject')]
    public function testAChatThatWasNeverSharedIsTheSameWithTheSwitchOffAndOn(bool $inProject): void
    {
        $seen = [];
        foreach ([false, true] as $on) {
            $this->switchSharing($on, $on);
            // A project of its own each time: a chat is told the titles of the others in its project.
            $chat = $this->newChat($this->ana, $inProject ? $this->newProject($this->ana) : null);
            $turn = \count($this->asked);
            $events = $this->say($this->ana, $chat, 'How wide is the niche?');
            $options = $this->asked[$turn]['options'];
            unset($options['perf_timer']);
            $seen[] = $this->withoutIds([
                'events' => array_values(array_filter($events, static fn (array $event): bool => 'perf' !== $event['status'])),
                'options' => array_filter($options, static fn (mixed $value): bool => null === $value || \is_scalar($value) || \is_array($value)),
                'messages' => $this->messages($this->ana, $chat),
                'rows' => $this->rows($chat),
            ], $chat);
        }

        self::assertSame($seen[0], $seen[1]);
        self::assertStringNotContainsString('authorId', $seen[1], 'the list has no new field');
        self::assertStringNotContainsString('queued', $seen[1]);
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
        self::assertResponseIsSuccessful();

        return self::events((string) $this->client->getInternalResponse()->getContent());
    }

    private function grant(Chat $chat, string $subjectType, int $subjectId, string $level = 'edit'): int
    {
        return $this->post($this->ana, '/api/v1/shares', [
            'kind' => 'conversation',
            'resource' => (string) $chat->getId(),
            'subjectType' => $subjectType,
            'subjectId' => $subjectId,
            'permission' => $level,
        ]);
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

    /**
     * @return list<array<string, mixed>>
     */
    private function messages(User $reader, Chat $chat): array
    {
        $this->authenticateClient($this->client, $reader);
        $this->client->request('GET', '/api/v1/chats/'.$chat->getId().'/messages');
        self::assertResponseIsSuccessful();

        return $this->json()['messages'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function members(User $reader): array
    {
        $this->authenticateClient($this->client, $reader);
        $this->client->request('GET', '/api/v1/chats/'.$this->chat->getId().'/members');
        self::assertResponseIsSuccessful();

        return $this->json()['members'];
    }

    /**
     * @return array{userId: int, name: string, initials: string, colorIndex: int, role: string}
     */
    private function member(User $user, string $name, string $initials, string $role): array
    {
        return ['userId' => (int) $user->getId(), 'name' => $name, 'initials' => $initials, 'colorIndex' => (int) $user->getId() % 8, 'role' => $role];
    }

    /** A file under a message of its owner in the chat. */
    private function fileIn(Chat $chat, User $owner): int
    {
        $file = (new File())
            ->setUserId((int) $owner->getId())
            ->setFileName('offer.pdf')
            ->setFilePath('shared-chat-test/'.uniqid().'.pdf')
            ->setFileType('pdf')
            ->setFileSize(1)
            ->setFileMime('application/pdf')
            ->setStatus('processed');
        $this->em->persist($file);
        $this->said($chat, 'Here it is.', $owner)->addFile($file);
        $this->em->flush();

        return (int) $file->getId();
    }

    private function paidBy(User $user): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BUSELOG WHERE BUSERID = ?', [$user->getId()]);
    }

    /**
     * What differs between two chats that behave the same: ids, tracks, times
     * and what was used today so far.
     *
     * @param array<string, mixed> $seen
     */
    private function withoutIds(array $seen, Chat $chat): string
    {
        // Her account too: its number can be that of a message in one of the two chats.
        $ids = [(int) $chat->getId(), $this->track, (int) $this->ana->getId(), ...array_map(
            static fn (Message $message): int => (int) $message->getId(),
            $this->em->getRepository(Message::class)->findBy(['chatId' => $chat->getId()]),
        )];
        $json = json_encode($seen, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT);
        $json = (string) preg_replace('/\b(?:'.implode('|', $ids).')\b/', '#', $json);

        return (string) preg_replace(
            ['/"(timestamp|run_id|runId|createdAt|todayTokens|todayCost)": "?[\w.-]+"?/', '/\d{4}-\d\d-\d\d[T ][\d:+-]+/', '/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/'],
            ['"$1": "#"', '#', '#'],
            $json,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded, 'Response was not JSON: '.$this->client->getResponse()->getContent());

        return $decoded;
    }
}
