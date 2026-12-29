<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\DesktopJob;
use App\Entity\Message;
use App\Entity\ProjectFile;
use App\Entity\Run;
use App\Entity\Share;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Service\Chat\Run\ChatRun;
use App\Service\Chat\Run\ChatRunBuffer;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Infrastructure\RedisService;
use App\Service\Research\Run\ResearchBudget;
use App\Service\Research\Run\ResearchBudgetConfig;
use App\Service\Research\Run\ResearchDepth;
use App\Service\Research\Run\ResearchRunRef;
use App\Service\Research\Run\ResearchRunState;
use App\Service\Research\Run\ResearchStateStore;
use App\Service\Run\RunIds;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Response;

/**
 * DELETE /api/v1/chats/{id}?onlyIfEmpty=1: what the app sends when it tidies
 * up empty chats by itself. Its list can be hours old, so the server decides.
 */
final class ChatDeleteOnlyIfEmptyTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ProjectFixturesTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $user;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->user = $this->newUser('empty-chat');
        $this->authenticateClient($this->client, $this->user);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testAnEmptyChatIsDeleted(): void
    {
        $chatId = $this->chat($this->user);

        $this->tidy($chatId);

        self::assertResponseIsSuccessful();
        self::assertSame(['success' => true], $this->body());
        self::assertFalse($this->exists($chatId));
    }

    public function testAChatWithAMessageIsKept(): void
    {
        $chatId = $this->chat($this->user);
        $this->message($chatId, 'IN');

        $this->tidy($chatId);

        $this->assertKept($chatId);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BMESSAGES WHERE BCHATID = ?', [$chatId]));
    }

    public function testAMessageSomebodyElseWroteKeepsTheChat(): void
    {
        $chatId = $this->chat($this->user);
        $this->message($chatId, 'OUT', $this->newUser('empty-chat-guest'));

        $this->tidy($chatId);

        $this->assertKept($chatId);
    }

    public function testAProjectFileFromTheChatKeepsIt(): void
    {
        $chatId = $this->chat($this->user);
        $file = $this->newProjectFile($this->newProject($this->user), 'plan.pdf');
        $this->em->getConnection()->update('BPROJECTFILES', ['BCHATID' => $chatId, 'BORIGIN' => ProjectFile::ORIGIN_CHAT], ['BFILEID' => (int) $file->getId()]);

        $this->tidy($chatId);

        $this->assertKept($chatId);
    }

    /**
     * Whoever was let into the chat may be at work there, also after the
     * share was taken back.
     *
     * @return iterable<string, array{bool}>
     */
    public static function whoIsAtWork(): iterable
    {
        yield 'its owner' => [true];
        yield 'somebody who was let in' => [false];
    }

    #[DataProvider('whoIsAtWork')]
    public function testARunThatIsNotOverKeepsTheChatAndAFinishedOneDoesNot(bool $owner): void
    {
        $person = $owner ? $this->user : $this->newUser('empty-chat-member');
        $open = $this->chat($this->user);
        $finished = $this->chat($this->user);
        foreach ([$open => Run::STATUS_WAITING, $finished => Run::STATUS_STOPPED] as $chatId => $status) {
            $run = new Run(RunIds::newId(new NativeClock()), Run::KIND_CHAT, (int) $person->getId(), 'chat', 'Compare the offers', time());
            $run->setChatId($chatId);
            $this->em->persist($run);
            $this->em->flush();
            $this->em->getConnection()->update('BRUNS', ['BSTATUS' => $status], ['BID' => $run->getId()]);
        }

        $this->tidy($open);
        $this->assertKept($open);

        $this->tidy($finished);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->exists($finished));
    }

    #[DataProvider('whoIsAtWork')]
    public function testAnOpenVoiceCallKeepsTheChatAndAnEndedOneDoesNot(bool $owner): void
    {
        $person = $owner ? $this->user : $this->newUser('empty-chat-member');
        $open = $this->chat($this->user);
        $ended = $this->chat($this->user);
        foreach ([$open => 'live', $ended => 'ended'] as $chatId => $status) {
            $this->em->persist((new VoiceSession())
                ->setUserId((int) $person->getId())
                ->setChatId($chatId)
                ->setModelId(1)
                ->setProvider('test')
                ->setStatus($status)
                ->setStarted(time())
                ->setClient('web')
                ->setTransport('webrtc'));
        }
        $this->em->flush();

        $this->tidy($open);
        $this->assertKept($open);

        $this->tidy($ended);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->exists($ended));
    }

    public function testAJobOnThePersonsComputerKeepsTheChatUntilItIsOver(): void
    {
        $open = $this->chat($this->user);
        $over = $this->chat($this->user);
        foreach ([$open => DesktopJob::STATUS_LEASED, $over => DesktopJob::STATUS_SUCCEEDED] as $chatId => $status) {
            $this->em->persist((new DesktopJob())
                ->setOwnerId((int) $this->user->getId())
                ->setChatId($chatId)
                ->setStatus($status)
                ->setCreated(time()));
        }
        $this->em->flush();

        $this->tidy($open);
        $this->assertKept($open);

        $this->tidy($over);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->exists($over));
    }

    /** Its number is all somebody else needs to name the chat, and such a job never writes into it. */
    public function testAJobOfSomebodyElseDoesNotKeepTheChat(): void
    {
        $chatId = $this->chat($this->user);
        $this->em->persist((new DesktopJob())
            ->setOwnerId((int) $this->newUser('empty-chat-other')->getId())
            ->setChatId($chatId)
            ->setStatus(DesktopJob::STATUS_LEASED)
            ->setCreated(time()));
        $this->em->flush();

        $this->tidy($chatId);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->exists($chatId));
    }

    #[DataProvider('whoIsAtWork')]
    public function testARunningAnswerKeepsTheChatBeforeItsQuestionIsStored(bool $owner): void
    {
        $redis = static::getContainer()->get(RedisService::class);
        if (!$redis->isAvailable()) {
            self::markTestSkipped('Redis is not reachable.');
        }
        $person = $owner ? $this->user : $this->newUser('empty-chat-member');
        $chatId = $this->chat($this->user);
        $buffer = new ChatRunBuffer($redis);
        $run = new ChatRun('run-'.uniqid(), ChatRunService::ownerKeyForUser((int) $person->getId()), $chatId, (string) time());
        self::assertTrue($buffer->save($run));

        try {
            $this->tidy($chatId);
            $this->assertKept($chatId);
        } finally {
            $buffer->forget($run);
        }

        $this->tidy($chatId);
        self::assertResponseIsSuccessful();
    }

    public function testAResearchKeepsTheChatUntilItsReportIsThere(): void
    {
        if (!static::getContainer()->get(RedisService::class)->isAvailable()) {
            self::markTestSkipped('Redis is not reachable.');
        }
        $chatId = $this->chat($this->user);
        $store = static::getContainer()->get(ResearchStateStore::class);
        $ref = ResearchRunRef::start((int) $this->user->getId(), ResearchDepth::Standard, 'What does a kitchen cost?', $chatId);
        $store->save(ResearchRunState::open($ref, ResearchBudget::for($ref->depth, ResearchBudgetConfig::defaults($ref->depth), $ref->createdAt)));

        try {
            $this->tidy($chatId);
            $this->assertKept($chatId);

            $store->markDelivered($ref->id);
            $this->tidy($chatId);
            self::assertResponseIsSuccessful();
        } finally {
            $store->delete($ref->id);
        }
    }

    public function testAChatThePersonNamedIsKept(): void
    {
        $chatId = $this->chat($this->user);
        $this->em->getConnection()->executeStatement('UPDATE BCHATS SET BTITLE = ? WHERE BID = ?', ['Kitchen plans', $chatId]);

        $this->tidy($chatId);

        $this->assertKept($chatId);
    }

    #[DataProvider('titlesOfANewChat')]
    public function testAChatWithTheTitleOfANewChatIsDeleted(?string $title): void
    {
        $chatId = $this->chat($this->user);
        $this->em->getConnection()->executeStatement('UPDATE BCHATS SET BTITLE = ? WHERE BID = ?', [$title, $chatId]);

        $this->tidy($chatId);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->exists($chatId));
    }

    /** @return iterable<string, array{?string}> */
    public static function titlesOfANewChat(): iterable
    {
        yield 'no title' => [null];
        yield 'blank' => ['  '];
        yield 'German' => ['Neuer Chat'];
        yield 'numbered' => ['Chat 12'];
    }

    public function testAPinnedChatIsKept(): void
    {
        $chatId = $this->chat($this->user);
        $this->em->getConnection()->update('BCHATS', ['BPINNED' => 1], ['BID' => $chatId]);

        $this->tidy($chatId);

        $this->assertKept($chatId);
    }

    public function testAChatWithAPublicLinkIsKept(): void
    {
        $chatId = $this->chat($this->user);
        $this->em->getConnection()->update('BCHATS', ['BISPUBLIC' => 1, 'BSHARETOKEN' => bin2hex(random_bytes(16))], ['BID' => $chatId]);

        $this->tidy($chatId);

        $this->assertKept($chatId);
    }

    public function testAChatSharedWithSomebodyIsKeptWithItsShare(): void
    {
        $chatId = $this->chat($this->user);
        $this->share($chatId, $this->newUser('empty-chat-member'), 'read');

        $this->tidy($chatId);

        $this->assertKept($chatId);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BSHARES WHERE BRESOURCEKIND = ? AND BRESOURCEID = ?', [ConversationKind::KEY, (string) $chatId]));
    }

    /** With "Can write" as well: only its owner tidies a chat away. */
    public function testSomebodyWhoMayWriteTidiesNothing(): void
    {
        $chatId = $this->chat($this->user);
        $member = $this->newUser('empty-chat-member');
        $this->share($chatId, $member, 'edit');
        $this->authenticateClient($this->client, $member);

        $this->tidy($chatId);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertTrue($this->exists($chatId));
    }

    public function testAShareOfAnotherChatDoesNotKeepThisOne(): void
    {
        $chatId = $this->chat($this->user);
        $shared = $this->chat($this->user);
        $this->em->persist((new Share())
            ->setResourceKind(ConversationKind::KEY)
            ->setResourceId((string) $shared)
            ->setSubjectType(Share::SUBJECT_EVERYONE)
            ->setSubjectId(0)
            ->setPermission('read')
            ->setGrantedBy((int) $this->user->getId()));
        $this->em->flush();

        $this->tidy($chatId);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->exists($chatId));
    }

    public function testAnotherAccountIsToldThereIsNoSuchChat(): void
    {
        $other = $this->newUser('empty-chat-other');
        $empty = $this->chat($other);
        $written = $this->chat($other);
        $this->message($written, 'IN', $other);

        foreach ([$empty, $written] as $chatId) {
            $this->tidy($chatId);

            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'the answer does not tell whether the chat has messages');
            self::assertTrue($this->exists($chatId));
        }
    }

    public function testDeletingByHandStillTakesTheMessagesAlong(): void
    {
        foreach (['', '?onlyIfEmpty=0', '?onlyIfEmpty=false'] as $query) {
            $chatId = $this->chat($this->user);
            $this->message($chatId, 'IN');

            $this->client->request('DELETE', '/api/v1/chats/'.$chatId.$query);

            self::assertResponseIsSuccessful();
            self::assertFalse($this->exists($chatId));
        }
    }

    public function testAValueThatIsNotABooleanDeletesNothing(): void
    {
        $chatId = $this->chat($this->user);

        $this->client->request('DELETE', '/api/v1/chats/'.$chatId.'?onlyIfEmpty=perhaps');

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertTrue($this->exists($chatId));
    }

    public function testTheNameWithoutAValueDeletesNothing(): void
    {
        foreach (['?onlyIfEmpty', '?onlyIfEmpty=', '?onlyIfEmpty=%20'] as $query) {
            $chatId = $this->chat($this->user);
            $this->message($chatId, 'IN');

            $this->client->request('DELETE', '/api/v1/chats/'.$chatId.$query);

            self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, $query.' is not a deletion by hand');
            self::assertTrue($this->exists($chatId));
            self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BMESSAGES WHERE BCHATID = ?', [$chatId]));
        }
    }

    private function tidy(int $chatId): void
    {
        $this->client->request('DELETE', '/api/v1/chats/'.$chatId.'?onlyIfEmpty=true');
    }

    private function assertKept(int $chatId): void
    {
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('chat_not_empty', $this->body()['code'] ?? null);
        self::assertTrue($this->exists($chatId));
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function exists(int $chatId): bool
    {
        return false !== $this->em->getConnection()->fetchOne('SELECT BID FROM BCHATS WHERE BID = ?', [$chatId]);
    }

    private function chat(User $owner): int
    {
        $chat = (new Chat())->setUserId((int) $owner->getId())->setTitle('New Chat')->setSource('web');
        $this->em->persist($chat);
        $this->em->flush();

        return (int) $chat->getId();
    }

    private function share(int $chatId, User $with, string $permission): void
    {
        $this->em->persist((new Share())
            ->setResourceKind(ConversationKind::KEY)
            ->setResourceId((string) $chatId)
            ->setSubjectType(Share::SUBJECT_USER)
            ->setSubjectId((int) $with->getId())
            ->setPermission($permission)
            ->setGrantedBy((int) $this->user->getId()));
        $this->em->flush();
    }

    private function message(int $chatId, string $direction, ?User $author = null): void
    {
        $chat = $this->em->find(Chat::class, $chatId);
        self::assertInstanceOf(Chat::class, $chat);
        $this->em->persist((new Message())
            ->setUserId((int) ($author ?? $this->user)->getId())
            ->setChat($chat)
            ->setText('What does the new kitchen cost?')
            ->setDirection($direction)
            ->setTrackingId(time())
            ->setProviderIndex('WEB')
            ->setDateTime(date('YmdHis'))
            ->setUnixTimestamp(time()));
        $this->em->flush();
    }
}
