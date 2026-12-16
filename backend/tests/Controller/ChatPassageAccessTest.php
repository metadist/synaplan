<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\Group;
use App\Entity\GroupMember;
use App\Entity\Message;
use App\Entity\Share;
use App\Entity\User;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Iam\ShareService;
use App\Service\RAG\VectorSearchService;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouteCollection;

/**
 * A cited passage of a chat opens for the chat's owner and for an account the
 * chat is shared with, and for no one else. The passage comes from the
 * owner's knowledge, so a share shows what the answer cited and nothing more.
 */
final class ChatPassageAccessTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;

    private const CITED = 'cited-chunk-1';
    private const UNCITED = 'uncited-chunk-2';
    private const PASSAGE = 'Section 14.3 lets the customer end the contract';
    private const HIDDEN = 'A passage of the owner that no answer cited';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    public static function probedRoutes(RouteCollection $routes): array
    {
        return ['api_chats_rag_chunk'];
    }

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    public function testTheOwnerAndTheRecipientReadACitedPassageAndNoOneElse(): void
    {
        $owner = $this->user('passage-owner');
        $recipient = $this->user('passage-recipient');
        $stranger = $this->user('passage-stranger');
        $chat = $this->chat($owner);
        $this->stubPassages((int) $owner->getId());
        $shares = static::getContainer()->get(ShareService::class);

        $this->read($owner, $chat, self::CITED);
        $this->assertPassage();

        $this->read($stranger, $chat, self::CITED);
        $this->assertNotFound();

        $this->read($recipient, $chat, self::CITED);
        $this->assertNotFound();

        $this->groupOf($owner, $recipient);
        $shares->grant($owner, ConversationKind::KEY, (string) $chat->getId(), Share::SUBJECT_USER, (int) $recipient->getId(), 'use');

        $this->read($recipient, $chat, self::CITED);
        $this->assertPassage();

        $this->read($recipient, $chat, self::UNCITED);
        $this->assertNotFound();

        $this->read($stranger, $chat, self::CITED);
        $this->assertNotFound();

        $shares->revoke($owner, ConversationKind::KEY, (string) $chat->getId(), Share::SUBJECT_USER, (int) $recipient->getId());

        $this->read($recipient, $chat, self::CITED);
        $this->assertNotFound();
    }

    public function testMyCopyOfASharedChatKeepsItsSourcesWhileTheShareLasts(): void
    {
        $owner = $this->user('passage-owner');
        $recipient = $this->user('passage-recipient');
        $chat = $this->chat($owner);
        $this->stubPassages((int) $owner->getId());
        $shares = static::getContainer()->get(ShareService::class);
        $this->groupOf($owner, $recipient);
        $shares->grant($owner, ConversationKind::KEY, (string) $chat->getId(), Share::SUBJECT_USER, (int) $recipient->getId(), 'use');

        $this->authenticateClient($this->client, $recipient);
        $this->client->request('POST', '/api/v1/chats/'.$chat->getId().'/continue');
        self::assertResponseStatusCodeSame(201);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $copy = $this->em->getRepository(Chat::class)->find((int) $body['chat']['id']);
        self::assertInstanceOf(Chat::class, $copy);

        $answer = $this->em->getRepository(Message::class)->findOneBy(['chatId' => $copy->getId(), 'direction' => 'OUT']);
        self::assertInstanceOf(Message::class, $answer);
        self::assertStringContainsString(self::CITED, (string) $answer->getMeta('rag_sources'));

        $this->read($recipient, $copy, self::CITED);
        $this->assertPassage();

        $this->read($recipient, $copy, self::UNCITED);
        $this->assertNotFound();

        $shares->revoke($owner, ConversationKind::KEY, (string) $chat->getId(), Share::SUBJECT_USER, (int) $recipient->getId());

        $this->read($recipient, $copy, self::CITED);
        $this->assertNotFound();
    }

    public function testAMissingChatIsNotFound(): void
    {
        $viewer = $this->user('passage-viewer');
        $this->authenticateClient($this->client, $viewer);

        $this->client->request('GET', '/api/v1/chats/999999999/rag/chunks/'.self::CITED);

        $this->assertNotFound();
    }

    private function read(User $as, Chat $chat, string $chunkId): void
    {
        $this->authenticateClient($this->client, $as);
        $this->client->request('GET', '/api/v1/chats/'.$chat->getId().'/rag/chunks/'.$chunkId);
        self::assertSame('api_chats_rag_chunk', $this->client->getRequest()->attributes->get('_route'));
    }

    private function assertPassage(): void
    {
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($body['success']);
        self::assertSame(self::PASSAGE, $body['text']);
    }

    private function assertNotFound(): void
    {
        self::assertResponseStatusCodeSame(404);
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString(self::PASSAGE, $content);
        self::assertStringNotContainsString(self::HIDDEN, $content);
    }

    /**
     * The owner's knowledge holds both chunks; the chat cites only one.
     */
    private function stubPassages(int $ownerId): void
    {
        $search = $this->createStub(VectorSearchService::class);
        $search->method('passage')->willReturnCallback(
            static function (int $userId, string $chunkId) use ($ownerId): ?array {
                if ($userId !== $ownerId) {
                    return null;
                }

                return match ($chunkId) {
                    self::CITED => self::passage(self::CITED, self::PASSAGE),
                    self::UNCITED => self::passage(self::UNCITED, self::HIDDEN),
                    default => null,
                };
            }
        );
        static::getContainer()->set(VectorSearchService::class, $search);
    }

    /**
     * @return array{chunkId: string, fileId: int, fileName: string, groupKey: string, text: string, startLine: int, endLine: int}
     */
    private static function passage(string $chunkId, string $text): array
    {
        return [
            'chunkId' => $chunkId,
            'fileId' => 9,
            'fileName' => 'contract.pdf',
            'groupKey' => 'docs',
            'text' => $text,
            'startLine' => 112,
            'endLine' => 119,
        ];
    }

    private function user(string $prefix): User
    {
        $user = new User();
        $user->setMail($prefix.'-'.bin2hex(random_bytes(4)).'@test.com');
        $user->setPw(password_hash('password', PASSWORD_BCRYPT));
        $user->setUserLevel('NEW');
        $user->setProviderId('local');
        $user->setCreated(date('YmdHis'));
        $user->setType('WEB');
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * The owner shares with people in a group they share; the stranger is in none.
     */
    private function groupOf(User ...$members): void
    {
        $group = new Group();
        $group->setName('Passage readers');
        $group->setSlug('passage-readers-'.bin2hex(random_bytes(4)));
        $this->em->persist($group);
        $this->em->flush();
        foreach ($members as $member) {
            $this->em->persist(new GroupMember((int) $group->getId(), (int) $member->getId()));
        }
        $this->em->flush();
    }

    private function chat(User $owner): Chat
    {
        $chat = new Chat();
        $chat->setUserId((int) $owner->getId());
        $chat->setTitle('Cited sources');
        $this->em->persist($chat);
        $this->em->flush();

        $message = new Message();
        $message->setUserId((int) $owner->getId());
        $message->setChat($chat);
        $message->setTrackingId(1);
        $message->setProviderIndex('openai');
        $message->setUnixTimestamp(time());
        $message->setDateTime(date('YmdHis'));
        $message->setText('The contract can end early [1].');
        $message->setDirection('OUT');
        $message->setStatus('complete');
        $this->em->persist($message);
        $this->em->flush();

        $message->setMeta('rag_sources', json_encode([[
            'n' => 1,
            'chunkId' => self::CITED,
            'fileId' => 9,
            'fileName' => 'contract.pdf',
            'groupKey' => 'docs',
            'score' => null,
            'startLine' => 112,
            'endLine' => 119,
        ]], JSON_THROW_ON_ERROR));
        $this->em->flush();

        return $chat;
    }
}
