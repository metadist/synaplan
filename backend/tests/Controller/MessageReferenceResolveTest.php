<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * `[Message:ID]` badges after a page reload (GET /api/v1/user/message-digests).
 *
 * A turn also cites the tail of the person's most recent other chat, whose
 * messages often have no digest. Those resolve to the message itself, and
 * only for the person who wrote it.
 */
final class MessageReferenceResolveTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $em = static::getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $this->userIds = [];
    }

    protected function tearDown(): void
    {
        if ([] !== $this->userIds && $this->em->isOpen()) {
            $connection = $this->em->getConnection();
            $ids = ['ids' => $this->userIds];
            $types = ['ids' => ArrayParameterType::INTEGER];
            $connection->executeStatement('DELETE FROM BMESSAGEDIGESTS WHERE BUSERID IN (:ids)', $ids, $types);
            $connection->executeStatement('DELETE FROM BMESSAGEMETA WHERE BMESSAGEID IN (SELECT BID FROM BMESSAGES WHERE BUSERID IN (:ids))', $ids, $types);
            $connection->executeStatement('DELETE FROM BMESSAGES WHERE BUSERID IN (:ids)', $ids, $types);
            $connection->executeStatement('DELETE FROM BCHATS WHERE BUSERID IN (:ids)', $ids, $types);
            $this->em->clear();
            foreach ($this->userIds as $userId) {
                $user = $this->em->find(User::class, $userId);
                if ($user instanceof User) {
                    $this->em->remove($user);
                }
            }
            $this->em->flush();
        }

        static::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testAnOwnMessageWithoutADigestResolvesToItsOwnText(): void
    {
        $owner = $this->createUser();
        $chat = $this->createChat($owner, 'web');
        $question = $this->createMessage($owner, $chat, 'IN', 'When is the rent due?', 1_700_000_000);
        $answer = $this->createMessage($owner, $chat, 'OUT', '<think>The user asks about the rent.</think>The rent is due on the 3rd.', 1_700_000_060);

        $body = $this->resolveAs($owner, [$question, $answer]);

        self::assertSame(2, $body['total']);
        self::assertSame([
            ['messageId' => $question, 'chatId' => $chat->getId(), 'title' => 'When is the rent due?', 'channel' => 'WEB', 'sourceDate' => 1_700_000_000],
            ['messageId' => $answer, 'chatId' => $chat->getId(), 'title' => 'The rent is due on the 3rd.', 'channel' => 'WEB', 'sourceDate' => 1_700_000_060],
        ], $body['digests']);
    }

    public function testADigestKeepsItsTitle(): void
    {
        $owner = $this->createUser();
        $chat = $this->createChat($owner, 'web');
        $message = $this->createMessage($owner, $chat, 'IN', 'Please draft the letter to the realtor.', 1_700_000_000);
        $this->insertDigest($owner, $message, (int) $chat->getId(), 'office rent letter to realtor');

        $body = $this->resolveAs($owner, [$message]);

        self::assertSame(1, $body['total']);
        self::assertSame('office rent letter to realtor', $body['digests'][0]['title']);
    }

    public function testADeletedMemoryEntryFallsBackToTheMessage(): void
    {
        $owner = $this->createUser();
        $chat = $this->createChat($owner, 'web');
        $message = $this->createMessage($owner, $chat, 'IN', 'Please draft the letter to the realtor.', 1_700_000_000);
        $this->insertDigest($owner, $message, (int) $chat->getId(), 'office rent letter to realtor', active: false);

        $body = $this->resolveAs($owner, [$message]);

        self::assertSame(1, $body['total']);
        self::assertSame('Please draft the letter to the realtor.', $body['digests'][0]['title']);
    }

    public function testAnotherAccountNeverResolvesSomeoneElsesMessage(): void
    {
        $owner = $this->createUser();
        $stranger = $this->createUser();
        $chat = $this->createChat($owner, 'web');
        $plain = $this->createMessage($owner, $chat, 'IN', 'My private plans for the weekend.', 1_700_000_000);
        $digested = $this->createMessage($owner, $chat, 'IN', 'My salary negotiation notes.', 1_700_000_060);
        $this->insertDigest($owner, $digested, (int) $chat->getId(), 'salary negotiation');

        $body = $this->resolveAs($stranger, [$plain, $digested]);

        self::assertSame(0, $body['total']);
        self::assertSame([], $body['digests']);
    }

    public function testBothTheMessageAndItsChatMustBelongToTheReader(): void
    {
        $owner = $this->createUser();
        $stranger = $this->createUser();
        $ownersChat = $this->createChat($owner, 'web');
        $strangersChat = $this->createChat($stranger, 'web');
        $strangersMessageInOwnersChat = $this->createMessage($stranger, $ownersChat, 'IN', 'Odd row one.', 1_700_000_000);
        $ownersMessageInStrangersChat = $this->createMessage($owner, $strangersChat, 'IN', 'Odd row two.', 1_700_000_000);
        $ids = [$strangersMessageInOwnersChat, $ownersMessageInStrangersChat];

        self::assertSame(0, $this->resolveAs($owner, $ids)['total']);
        self::assertSame(0, $this->resolveAs($stranger, $ids)['total']);
    }

    public function testMessagesTheTailNeverQuotesStayUnresolved(): void
    {
        $owner = $this->createUser();
        $projectChat = $this->createChat($owner, 'web');
        $projectChat->setProjectId(random_int(900_000_000, 990_000_000));
        $widgetChat = $this->createChat($owner, 'widget');
        $webChat = $this->createChat($owner, 'web');
        $this->em->flush();

        $inProjectChat = $this->createMessage($owner, $projectChat, 'IN', 'Project roadmap draft.', 1_700_000_000);
        $inWidgetChat = $this->createMessage($owner, $widgetChat, 'IN', 'Widget visitor question.', 1_700_000_000);
        $writtenInProject = $this->createMessage($owner, $webChat, 'IN', 'Written while a project was open.', 1_700_000_000, project: true);
        $unknown = $writtenInProject + 1_000_000;

        $body = $this->resolveAs($owner, [$inProjectChat, $inWidgetChat, $writtenInProject, $unknown]);

        self::assertSame(0, $body['total']);
    }

    /**
     * @param list<int> $messageIds
     *
     * @return array{digests: list<array<string, mixed>>, total: int}
     */
    private function resolveAs(User $user, array $messageIds): array
    {
        $this->authenticateClient($this->client, $user);
        $this->client->request('GET', '/api/v1/user/message-digests', ['ids' => implode(',', $messageIds)]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['digests'] ?? null);
        self::assertIsInt($decoded['total'] ?? null);

        /** @var array{digests: list<array<string, mixed>>, total: int} $body */
        $body = $decoded;

        return $body;
    }

    private function createUser(): User
    {
        $user = (new User())
            ->setMail('ref-'.bin2hex(random_bytes(6)).'@example.com')
            ->setType('WEB')
            ->setProviderId('ref'.bin2hex(random_bytes(8)))
            ->setUserLevel('NEW');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();
        $id = $user->getId();
        self::assertNotNull($id);
        $this->userIds[] = $id;

        return $user;
    }

    private function createChat(User $user, string $source): Chat
    {
        $chat = (new Chat())->setUserId((int) $user->getId())->setTitle('Reference test')->setSource($source);
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function createMessage(User $user, Chat $chat, string $direction, string $text, int $timestamp, bool $project = false): int
    {
        $message = (new Message())
            ->setUserId((int) $user->getId())
            ->setChat($chat)
            ->setTrackingId(random_int(1, 1_000_000))
            ->setProviderIndex('WEB')
            ->setUnixTimestamp($timestamp)
            ->setDateTime(date('YmdHis', $timestamp))
            ->setMessageType('WEB')
            ->setFile(0)
            ->setTopic('CHAT')
            ->setLanguage('en')
            ->setText($text)
            ->setDirection($direction)
            ->setStatus('complete');
        if ($project) {
            $message->setMeta(MessageMeta::KEY_PROJECT, '42');
        }
        $this->em->persist($message);
        $this->em->flush();
        $id = $message->getId();
        self::assertNotNull($id);

        return $id;
    }

    private function insertDigest(User $user, int $messageId, int $chatId, string $title, bool $active = true): void
    {
        $stmt = $this->em->getConnection()->prepare(
            <<<'SQL'
                INSERT INTO BMESSAGEDIGESTS
                    (BID, BUSERID, BCHATID, BMESSAGEID, BTITLE, BCHANNEL, BSOURCEDATE, BACTIVE, BCREATED)
                VALUES
                    (:id, :userId, :chatId, :messageId, :title, 'web', 1700000000, :active, 1700000000)
                SQL,
        );
        $stmt->bindValue('id', random_int(8_000_000_000_000, 8_800_000_000_000));
        $stmt->bindValue('userId', (int) $user->getId());
        $stmt->bindValue('chatId', $chatId);
        $stmt->bindValue('messageId', $messageId);
        $stmt->bindValue('title', $title);
        $stmt->bindValue('active', $active ? 1 : 0);
        $stmt->executeStatement();
    }
}
