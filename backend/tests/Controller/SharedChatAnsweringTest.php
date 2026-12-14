<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use Doctrine\Persistence\ObjectManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A shared link opened while the answer is still being written says so, and
 * the finished answer shows on the next read. A chat run writes its answer
 * row when it starts and fills the text when it ends; that empty row used to
 * reach the reader as a finished answer, so the shared chat looked lost.
 */
final class SharedChatAnsweringTest extends WebTestCase
{
    private const QUESTION = 'Which partners should we contact first?';
    private const ANSWER = 'Start with the three hosting partners.';

    private int $sentAt = 1_796_941_516;

    public function testAnUnfinishedAnswerIsLeftOutAndTheReaderIsToldToComeBack(): void
    {
        $client = static::createClient();
        $em = $client->getContainer()->get('doctrine')->getManager();

        $owner = $this->user($em);
        $chat = $this->chat($em, $owner);
        $this->message($em, $chat, $owner, 'IN', self::QUESTION, 'processing');
        $answer = $this->message($em, $chat, $owner, 'OUT', '', 'processing');

        $body = $this->read($client, $chat);

        self::assertTrue($body['answering']);
        self::assertSame([self::QUESTION], array_column($body['messages'], 'text'));

        $answer->setText(self::ANSWER);
        $answer->setStatus('complete');
        $em->flush();
        $question = $em->getRepository(Message::class)->findOneBy(['chatId' => $chat->getId(), 'direction' => 'IN']);
        self::assertInstanceOf(Message::class, $question);
        $question->setStatus('complete');
        $em->flush();

        $body = $this->read($client, $chat);

        self::assertFalse($body['answering']);
        self::assertSame([self::QUESTION, self::ANSWER], array_column($body['messages'], 'text'));
    }

    public function testAQuestionStillWaitingForItsFirstWordCountsAsAnswering(): void
    {
        $client = static::createClient();
        $em = $client->getContainer()->get('doctrine')->getManager();

        $owner = $this->user($em);
        $chat = $this->chat($em, $owner);
        $this->message($em, $chat, $owner, 'IN', self::QUESTION, 'processing');

        $body = $this->read($client, $chat);

        self::assertTrue($body['answering']);
        self::assertSame([self::QUESTION], array_column($body['messages'], 'text'));
    }

    public function testAFailedAnswerIsShownBecauseItIsFinished(): void
    {
        $client = static::createClient();
        $em = $client->getContainer()->get('doctrine')->getManager();

        $owner = $this->user($em);
        $chat = $this->chat($em, $owner);
        $this->message($em, $chat, $owner, 'IN', self::QUESTION, 'error');
        $this->message($em, $chat, $owner, 'OUT', 'The answer took too long.', 'error');

        $body = $this->read($client, $chat);

        self::assertFalse($body['answering']);
        self::assertSame([self::QUESTION, 'The answer took too long.'], array_column($body['messages'], 'text'));
    }

    /**
     * @return array{answering: bool, messages: list<array{text: string}>}
     */
    private function read(KernelBrowser $client, Chat $chat): array
    {
        $client->request('GET', '/api/v1/chats/shared/'.$chat->getShareToken());
        self::assertResponseIsSuccessful();

        /** @var array{answering: bool, messages: list<array{text: string}>} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }

    private function user(ObjectManager $em): User
    {
        $user = new User();
        $user->setMail('answering'.bin2hex(random_bytes(4)).'@test.com');
        $user->setPw(password_hash('password', PASSWORD_BCRYPT));
        $user->setUserLevel('NEW');
        $user->setProviderId('local');
        $user->setCreated(date('YmdHis'));
        $user->setType('WEB');
        $user->setEmailVerified(true);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function chat(ObjectManager $em, User $user): Chat
    {
        $chat = new Chat();
        $chat->setUserId((int) $user->getId());
        $chat->setTitle('Partner list');
        $chat->setIsPublic(true);
        $chat->generateShareToken();
        $em->persist($chat);
        $em->flush();

        return $chat;
    }

    private function message(ObjectManager $em, Chat $chat, User $user, string $direction, string $text, string $status): Message
    {
        $message = new Message();
        $message->setUserId((int) $user->getId());
        $message->setChat($chat);
        $message->setTrackingId(1);
        $message->setProviderIndex('WEB');
        $message->setUnixTimestamp(++$this->sentAt);
        $message->setDateTime(date('YmdHis'));
        $message->setText($text);
        $message->setDirection($direction);
        $message->setStatus($status);
        $em->persist($message);
        $em->flush();

        return $message;
    }
}
