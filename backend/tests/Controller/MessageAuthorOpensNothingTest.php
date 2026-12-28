<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Trait\CreatesTestEntities;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A message that somebody else wrote is still a row of its chat: the account
 * of the chat reads all of it, and its messages say who wrote them. Nothing
 * else names the author, and a stranger with the public link is not told
 * that several people wrote there. And the stored author opens nothing: the
 * person named there reaches the chat, the message and its turn no better
 * than any other account.
 */
final class MessageAuthorOpensNothingTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use CreatesTestEntities;

    private KernelBrowser $client;
    private User $owner;
    private User $writer;
    private Chat $chat;
    private Message $question;
    private Message $answer;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->owner = $this->createUser('author-chat-owner');
        $this->writer = $this->createUser('author-chat-writer');
        $this->chat = $this->persistEntity((new Chat())->setUserId((int) $this->owner->getId())->setTitle('Kitchen niche'));
        $this->question = $this->message('IN', 'The niche is two metres wide.')->setAuthorId((int) $this->writer->getId());
        $this->answer = $this->message('OUT', 'Then the long worktop fits.');
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM BMESSAGES WHERE BCHATID = ?', [(int) $this->chat->getId()]);
        $this->removeCreatedEntities();
        parent::tearDown();
    }

    public function testTheAccountOfTheChatReadsAMessageSomebodyElseWrote(): void
    {
        $this->authenticateClient($this->client, $this->owner);

        $messages = $this->get('/api/v1/chats/'.$this->chat->getId().'/messages')['messages'] ?? null;

        self::assertIsArray($messages);
        self::assertSame(
            ['The niche is two metres wide.', 'Then the long worktop fits.'],
            array_column($messages, 'text'),
        );
        self::assertSame('The niche is two metres wide.', $this->get('/api/v1/messages/'.$this->question->getId())['message']['text'] ?? null);
    }

    public function testOnlyTheMessagesOfTheChatNameTheAuthor(): void
    {
        $this->authenticateClient($this->client, $this->owner);
        $chatId = $this->chat->getId();

        $seen = [
            'the messages of the chat' => $this->get('/api/v1/chats/'.$chatId.'/messages'),
            'the chat' => $this->get('/api/v1/chats/'.$chatId),
            'one message' => $this->get('/api/v1/messages/'.$this->question->getId()),
        ];

        $this->client->request('POST', '/api/v1/chats/'.$chatId.'/share', [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['enable' => true]));
        self::assertResponseIsSuccessful();
        $token = $this->body()['shareToken'] ?? null;
        self::assertIsString($token);
        $this->client->getCookieJar()->clear();
        $seen['the public link'] = $this->get('/api/v1/chats/shared/'.$token);
        self::assertNotSame([], $seen['the public link']['messages'] ?? [], 'the link shows the chat');

        $writer = (int) $this->writer->getId();
        self::assertSame([$writer, null], array_column($seen['the messages of the chat']['messages'] ?? [], 'authorId'));
        self::assertSame($writer, $seen['one message']['message']['authorId'] ?? null);
        self::assertSame([], self::keysNamingAnAuthor($seen['the chat']), 'the chat');
        self::assertSame([], self::keysNamingAnAuthor($seen['the public link']), 'the public link');
        foreach ($seen as $where => $payload) {
            self::assertStringNotContainsString($this->writer->getMail(), (string) json_encode($payload), $where);
        }
    }

    public function testTheStoredAuthorOpensNothing(): void
    {
        $this->authenticateClient($this->client, $this->writer);
        $chatId = $this->chat->getId();

        foreach ([
            '/api/v1/chats/'.$chatId,
            '/api/v1/chats/'.$chatId.'/messages',
            '/api/v1/messages/'.$this->question->getId(),
            '/api/v1/messages/'.$this->answer->getId().'/export',
        ] as $path) {
            $this->client->request('GET', $path);
            self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404], $path);
            self::assertStringNotContainsString('niche', (string) $this->client->getResponse()->getContent(), $path);
        }

        $this->client->request('POST', '/api/v1/messages/again', [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'originalMessageId' => $this->question->getId(),
        ]));
        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode(), 'their own message, but not their chat');

        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BMESSAGES WHERE BCHATID = ?', [(int) $chatId]), 'and nothing was written');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BMESSAGES WHERE BUSERID = ?', [(int) $this->writer->getId()]));
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $path): array
    {
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful($path);

        return $this->body();
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);

        return $body;
    }

    /**
     * @param array<mixed> $payload
     *
     * @return list<string>
     */
    private static function keysNamingAnAuthor(array $payload): array
    {
        $keys = [];
        foreach ($payload as $key => $value) {
            if (\is_string($key) && false !== stripos($key, 'author')) {
                $keys[] = $key;
            }
            if (\is_array($value)) {
                $keys = [...$keys, ...self::keysNamingAnAuthor($value)];
            }
        }

        return array_values(array_unique($keys));
    }

    private function message(string $direction, string $text): Message
    {
        return $this->persistEntity((new Message())
            ->setUserId((int) $this->owner->getId())
            ->setChat($this->chat)
            ->setTrackingId(4243)
            ->setProviderIndex('WEB')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setMessageType('WEB')
            ->setDirection($direction)
            ->setStatus('complete')
            ->setText($text));
    }
}
