<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Tests\Trait\AuthenticatedTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Continue response" stores a hidden request ("Continue your previous
 * response.") and settles it with the turn. A reload must still show one
 * question and one answer.
 */
final class ChatHistoryHidesContinueRequestTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private $client;
    private $em;
    private ?User $user = null;
    private string $token = '';

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = $this->client->getContainer()->get('doctrine')->getManager();

        $this->user = new User();
        $this->user->setMail('continue-hidden@example.com');
        $this->user->setPw(password_hash('testpass', PASSWORD_BCRYPT));
        $this->user->setUserLevel('PRO');
        $this->user->setProviderId('test-provider');
        $this->user->setCreated(date('YmdHis'));
        $this->em->persist($this->user);
        $this->em->flush();

        $this->token = $this->authenticateClient($this->client, $this->user);
    }

    protected function tearDown(): void
    {
        if ($this->user) {
            if (!$this->em->isOpen()) {
                self::bootKernel();
                $this->em = self::getContainer()->get('doctrine')->getManager();
            }
            foreach ($this->em->getRepository(Chat::class)->findBy(['userId' => $this->user->getId()]) as $chat) {
                $this->em->remove($chat);
            }
            $user = $this->em->find(User::class, $this->user->getId());
            if ($user) {
                $this->em->remove($user);
            }
            $this->em->flush();
        }

        static::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testTheContinueRequestIsLeftOutOfTheHistory(): void
    {
        $chat = new Chat();
        $chat->setUserId($this->user->getId());
        $chat->setTitle('Continued answer');
        $chat->setCreatedAt(new \DateTime());
        $chat->setUpdatedAt(new \DateTime());
        $this->em->persist($chat);
        $this->em->flush();

        $now = time();
        $this->message($chat, 'IN', 'Write a long essay.', 'CHAT', 'complete', $now);
        $this->message($chat, 'OUT', 'The essay, continued.', 'CHAT', 'complete', $now + 1);
        // Stored hidden, then settled with the turn as the persister does.
        $this->message($chat, 'IN', 'Continue your previous response.', 'CONTINUE', Message::STATUS_HIDDEN, $now + 2)
            ->setStatus('complete');
        $this->em->flush();

        $this->client->request('GET', '/api/v1/chats/'.$chat->getId().'/messages', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ]);

        $this->assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $texts = array_map(static fn (array $m): string => (string) $m['text'], $response['messages']);

        self::assertSame(['Write a long essay.', 'The essay, continued.'], $texts);
        self::assertSame(2, $response['pagination']['total']);
    }

    public function testTheContinueRequestIsLeftOutOfASharedChat(): void
    {
        $chat = new Chat();
        $chat->setUserId($this->user->getId());
        $chat->setTitle('Shared continued answer');
        $chat->setCreatedAt(new \DateTime());
        $chat->setUpdatedAt(new \DateTime());
        $chat->setShareToken('continue-hidden-'.bin2hex(random_bytes(8)));
        $chat->setIsPublic(true);
        $this->em->persist($chat);
        $this->em->flush();

        $now = time();
        $this->message($chat, 'IN', 'Write a long essay.', 'CHAT', 'complete', $now);
        $this->message($chat, 'OUT', 'The essay, continued.', 'CHAT', 'complete', $now + 1);
        $this->message($chat, 'IN', 'Continue your previous response.', 'CONTINUE', Message::STATUS_HIDDEN, $now + 2)
            ->setStatus('complete');
        $this->em->flush();

        $this->client->request('GET', '/api/v1/chats/shared/'.$chat->getShareToken());

        $this->assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $texts = array_map(static fn (array $m): string => (string) $m['text'], $response['messages']);

        self::assertSame(['Write a long essay.', 'The essay, continued.'], $texts);
    }

    private function message(Chat $chat, string $direction, string $text, string $topic, string $status, int $at): Message
    {
        $message = new Message();
        $message->setUserId($this->user->getId());
        $message->setChat($chat);
        $message->setTrackingId($at);
        $message->setUnixTimestamp($at);
        $message->setDateTime(date('YmdHis', $at));
        $message->setText($text);
        $message->setDirection($direction);
        $message->setTopic($topic);
        $message->setProviderIndex('WEB');
        $message->setStatus($status);
        $this->em->persist($message);

        return $message;
    }
}
