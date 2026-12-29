<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\GuestSession;
use App\Entity\Message;
use App\Entity\Run;
use App\Entity\User;
use App\Service\Chat\GuestSessionService;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * A guest who signs in keeps the guest chat (§0 #210). Every guest writes as
 * the one shared processing account, so only the guest session proves which
 * chat is whose, and only the guest account's own rows of that chat move.
 */
final class GuestChatHandoverControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;

    private const ROUTE = '/api/v1/chats/guest-claim';

    private KernelBrowser $client;
    private User $processor;

    /** @var list<string> */
    private array $sessionIds = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $processor = static::getContainer()->get(GuestSessionService::class)->getProcessingUser();
        self::assertNotNull($processor);
        $this->processor = $processor;
    }

    protected function tearDown(): void
    {
        $connection = $this->em->getConnection();
        foreach ($this->createdEntities as $entity) {
            if ($entity instanceof Chat && null !== $entity->getId()) {
                $chatId = (int) $entity->getId();
                $connection->executeStatement('DELETE FROM BRUNS WHERE BCHATID = ?', [$chatId]);
                $connection->executeStatement('DELETE FROM BCHATSUMMARIES WHERE BCHATID = ?', [$chatId]);
                $connection->executeStatement('DELETE a FROM BMESSAGE_FILE_ATTACHMENTS a INNER JOIN BMESSAGES m ON m.BID = a.BMESSAGEID WHERE m.BCHATID = ?', [$chatId]);
                $connection->executeStatement('DELETE FROM BMESSAGES WHERE BCHATID = ?', [$chatId]);
            }
        }
        foreach ($this->sessionIds as $sessionId) {
            $connection->executeStatement('DELETE FROM BGUEST_SESSIONS WHERE BSESSIONID = ?', [$sessionId]);
        }
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testASignedInMemberKeepsTheGuestChatWithItsAnswersFilesAndRuns(): void
    {
        $member = $this->createUser('guest-handover-member');
        [$sessionId, $chat] = $this->guestChat();
        $file = $this->generatedFile($chat);
        $run = $this->chatRun($chat, Run::STATUS_COMPLETED);
        $this->em->getConnection()->executeStatement(
            'INSERT INTO BCHATSUMMARIES (BCHATID, BUSERID, BSUMMARY, BUPTOMESSAGEID, BSUMMARIZEDCOUNT, BFINGERPRINT, BUPDATED) VALUES (?, ?, ?, 0, 0, ?, ?)',
            [(int) $chat->getId(), (int) $this->processor->getId(), 'Guest summary', 'handover-test', time()],
        );

        $this->claim($member, $sessionId);

        self::assertResponseIsSuccessful();
        self::assertSame((int) $chat->getId(), $this->json()['chatId']);

        $this->em->clear();
        $kept = $this->em->find(Chat::class, $chat->getId());
        self::assertSame($member->getId(), $kept?->getUserId());
        self::assertSame(Chat::SOURCE_WEB, $kept->getSource());
        self::assertNull($kept->getTitle(), 'The "Guest Chat • …" label gives way to the first message.');
        foreach ($this->em->getRepository(Message::class)->findBy(['chatId' => $chat->getId()]) as $message) {
            self::assertSame($member->getId(), $message->getUserId());
            self::assertSame($member->getId(), Message::personOf($message), 'A guest wrote as nobody, so a turn on the message runs for its new account.');
        }
        self::assertSame($member->getId(), $this->em->find(File::class, $file->getId())?->getUserId());
        self::assertSame($member->getId(), $this->em->find(Run::class, $run->getId())?->getUserId());
        self::assertSame(
            (int) $member->getId(),
            (int) $this->em->getConnection()->fetchOne('SELECT BUSERID FROM BCHATSUMMARIES WHERE BCHATID = ?', [(int) $chat->getId()]),
            'An erasure of the account finds the summary of its chat.',
        );

        $this->authenticateClient($this->client, $this->em->find(User::class, $member->getId()));
        $this->client->request('GET', '/api/v1/chats/'.$chat->getId().'/messages');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $this->json()['messages']);

        $this->client->request('GET', '/api/v1/files/'.$file->getId().'/download');
        self::assertResponseIsSuccessful();
    }

    public function testTheGuestSessionReachesTheChatNoLonger(): void
    {
        $member = $this->createUser('guest-handover-member');
        [$sessionId, $chat] = $this->guestChat();
        $file = $this->generatedFile($chat);

        $this->claim($member, $sessionId);
        self::assertResponseIsSuccessful();

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/guest/messages/'.$sessionId);
        self::assertSame([], $this->json()['messages'] ?? []);

        $this->client->request('GET', '/api/v1/guest/files/'.$sessionId.'/'.$file->getId().'/download');
        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testASecondAccountCannotTakeTheChatAfterwards(): void
    {
        $first = $this->createUser('guest-handover-first');
        $second = $this->createUser('guest-handover-second');
        [$sessionId, $chat] = $this->guestChat();

        $this->claim($first, $sessionId);
        self::assertResponseIsSuccessful();

        $this->claim($second, $sessionId);
        self::assertResponseStatusCodeSame(404);

        $this->em->clear();
        self::assertSame($first->getId(), $this->em->find(Chat::class, $chat->getId())?->getUserId());
    }

    public function testAnotherGuestsChatStaysWhereItIs(): void
    {
        $member = $this->createUser('guest-handover-member');
        [$mine] = $this->guestChat();
        [, $theirs] = $this->guestChat();

        $this->claim($member, $mine);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        self::assertSame($this->processor->getId(), $this->em->find(Chat::class, $theirs->getId())?->getUserId());
        foreach ($this->em->getRepository(Message::class)->findBy(['chatId' => $theirs->getId()]) as $message) {
            self::assertSame($this->processor->getId(), $message->getUserId());
        }
    }

    public function testAChatThatIsStillAnsweringIsNotMovedYet(): void
    {
        $member = $this->createUser('guest-handover-member');
        [$sessionId, $chat] = $this->guestChat();
        $this->chatRun($chat, Run::STATUS_RUNNING);

        $this->claim($member, $sessionId);

        self::assertResponseStatusCodeSame(409);
        $this->em->clear();
        self::assertSame($this->processor->getId(), $this->em->find(Chat::class, $chat->getId())?->getUserId());
    }

    public function testAnUnknownExpiredOrEmptySessionIsNotFound(): void
    {
        $member = $this->createUser('guest-handover-member');

        $this->claim($member, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(404);

        [$expired, $chat] = $this->guestChat();
        $this->em->getConnection()->executeStatement('UPDATE BGUEST_SESSIONS SET BEXPIRES = ? WHERE BSESSIONID = ?', [time() - 60, $expired]);
        $this->claim($member, $expired);
        self::assertResponseStatusCodeSame(404);
        $this->em->clear();
        self::assertSame($this->processor->getId(), $this->em->find(Chat::class, $chat->getId())?->getUserId());

        $empty = $this->guestSession();
        $this->claim($member, $empty);
        self::assertResponseStatusCodeSame(404);
    }

    public function testASessionIdThatIsNoUuidIsRefused(): void
    {
        $member = $this->createUser('guest-handover-member');

        $this->claim($member, 'not-a-uuid');

        self::assertResponseStatusCodeSame(400);
    }

    public function testTheGuestAccountItselfCannotTakeAChat(): void
    {
        [$sessionId, $chat] = $this->guestChat();

        $this->claim($this->processor, $sessionId);

        self::assertResponseStatusCodeSame(404);
        $this->em->clear();
        self::assertSame($this->processor->getId(), $this->em->find(Chat::class, $chat->getId())?->getUserId());
    }

    public function testNobodySignedInGets401(): void
    {
        [$sessionId] = $this->guestChat();

        $this->client->request('POST', self::ROUTE, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['sessionId' => $sessionId], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(401);
    }

    private function claim(User $as, string $sessionId): void
    {
        $this->client->getCookieJar()->clear();
        $this->authenticateClient($this->client, $as);
        $this->client->request('POST', self::ROUTE, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['sessionId' => $sessionId], \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function guestSession(): string
    {
        $sessionId = Uuid::v4()->toRfc4122();
        $session = new GuestSession();
        $session->setSessionId($sessionId);
        $session->setMaxMessages(5);
        $this->em->persist($session);
        $this->em->flush();
        $this->sessionIds[] = $sessionId;

        return $sessionId;
    }

    /**
     * A guest session with its chat: a question and an answer, both written
     * by the shared guest account, as the guest routes write them.
     *
     * @return array{0: string, 1: Chat}
     */
    private function guestChat(): array
    {
        $sessionId = $this->guestSession();
        $now = new \DateTime();
        $chat = $this->persistEntity((new Chat())
            ->setUserId((int) $this->processor->getId())
            ->setTitle('Guest Chat • '.substr($sessionId, 0, 8))
            ->setSource('guest')
            ->setCreatedAt($now)
            ->setUpdatedAt($now));

        foreach (['IN' => 'Guest question', 'OUT' => 'Guest answer'] as $direction => $text) {
            $message = (new Message())
                ->setUserId((int) $this->processor->getId())
                ->setChat($chat)
                ->setTrackingId(random_int(1_000_000_000, 9_999_999_999))
                ->setDirection($direction)
                ->setUnixTimestamp(time())
                ->setDateTime(date('YmdHis'))
                ->setText($text);
            $this->em->persist($message);
        }

        $session = $this->em->getRepository(GuestSession::class)->findOneBy(['sessionId' => $sessionId]);
        self::assertNotNull($session);
        $session->setChatId((int) $chat->getId());
        $this->em->flush();

        return [$sessionId, $chat];
    }

    private function generatedFile(Chat $chat): File
    {
        $relativePath = 'guest_test/'.uniqid('', true).'_handover.txt';
        $absolutePath = static::getContainer()->getParameter('kernel.project_dir').'/var/uploads/'.$relativePath;
        if (!is_dir(dirname($absolutePath))) {
            mkdir(dirname($absolutePath), 0777, true);
        }
        file_put_contents($absolutePath, 'Generated for the guest.');

        $file = $this->persistEntity((new File())
            ->setUserId((int) $this->processor->getId())
            ->setFilePath($relativePath)
            ->setFileType('txt')
            ->setFileName('handover.txt')
            ->setFileSize(24)
            ->setFileMime('text/plain')
            ->setFileText('Generated for the guest.')
            ->setSource('generated'));

        $answer = $this->em->getRepository(Message::class)->findOneBy(['chatId' => $chat->getId(), 'direction' => 'OUT']);
        self::assertNotNull($answer);
        $answer->addFile($file);
        $this->em->flush();

        return $file;
    }

    private function chatRun(Chat $chat, string $status): Run
    {
        $run = new Run((string) new Ulid(), Run::KIND_CHAT, (int) $this->processor->getId(), ChatRunRecords::ORIGIN, 'Guest question', time());
        $run->setChatId((int) $chat->getId());
        $run->setStartedBy((int) $this->processor->getId());
        if (Run::STATUS_QUEUED !== $status) {
            $run->progress($status, null, 1, 0, null, time());
        }
        $this->em->persist($run);
        $this->em->flush();

        return $run;
    }
}
