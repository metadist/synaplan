<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Repository\ChatBeginQuery;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * #3527: a memory that changed since a conversation began wins over the
 * summary of its older turns. That needs the time the chat began.
 */
final class ChatBeginQueryTest extends KernelTestCase
{
    private const OWNER_ID = 987_654_331;
    private const BEGAN = 1_800_000_000;

    private EntityManagerInterface $em;
    private ChatBeginQuery $chatBegin;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->chatBegin = static::getContainer()->get(ChatBeginQuery::class);
    }

    public function testItGivesTheTimeOfTheFirstMessage(): void
    {
        $chat = $this->chat();
        $this->message($chat, self::BEGAN, 'CHAT');
        $this->message($chat, self::BEGAN + 60, 'CHAT');

        self::assertSame(self::BEGAN, $this->chatBegin->firstMessageTime((int) $chat->getId()));
    }

    public function testTheEarliestTimeCountsNotTheLowestId(): void
    {
        // A messenger keeps the sender's time: the message stored first can be the later one.
        $chat = $this->chat();
        $this->message($chat, self::BEGAN + 300, 'CHAT');
        $this->message($chat, self::BEGAN + 100, 'CHAT');

        self::assertSame(self::BEGAN + 100, $this->chatBegin->firstMessageTime((int) $chat->getId()));
    }

    public function testAFailedFirstTurnCountsBecauseTheSummaryKeepsIt(): void
    {
        $chat = $this->chat();
        $this->message($chat, self::BEGAN, Message::FAILED_TOPIC);
        $this->message($chat, self::BEGAN + 60, 'CHAT');

        self::assertSame(self::BEGAN, $this->chatBegin->firstMessageTime((int) $chat->getId()));
    }

    public function testWhatTheSummaryNeverReadsIsPassedOver(): void
    {
        $chat = $this->chat();
        $this->message($chat, self::BEGAN, 'CHAT', Message::STATUS_UNANSWERED);
        $this->message($chat, self::BEGAN + 10, 'CHAT', Message::STATUS_WAITING);
        $this->message($chat, self::BEGAN + 20, Message::CONTINUE_TOPIC, Message::STATUS_HIDDEN);
        $this->message($chat, self::BEGAN + 30, Message::CONTINUE_TOPIC);
        $this->message($chat, self::BEGAN + 60, 'CHAT');

        self::assertSame(self::BEGAN + 60, $this->chatBegin->firstMessageTime((int) $chat->getId()));
    }

    public function testAChatWithOnlySuchMessagesHasNoBeginning(): void
    {
        $chat = $this->chat();
        $this->message($chat, self::BEGAN, 'CHAT', Message::STATUS_UNANSWERED);

        self::assertNull($this->chatBegin->firstMessageTime((int) $chat->getId()));
    }

    public function testAChatWithoutMessagesHasNoBeginning(): void
    {
        self::assertNull($this->chatBegin->firstMessageTime((int) $this->chat()->getId()));
    }

    public function testAnotherChatsMessagesDoNotCount(): void
    {
        $this->message($this->chat(), self::BEGAN - 3600, 'CHAT');
        $chat = $this->chat();
        $this->message($chat, self::BEGAN, 'CHAT');

        self::assertSame(self::BEGAN, $this->chatBegin->firstMessageTime((int) $chat->getId()));
    }

    private function chat(): Chat
    {
        $chat = (new Chat())->setUserId(self::OWNER_ID)->setTitle('Long chat')->setSource('web');
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function message(Chat $chat, int $written, string $topic, string $status = 'complete'): void
    {
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setText('Meine Lieblingsfarbe ist Teal.')
            ->setDirection('IN')
            ->setTrackingId($written)
            ->setProviderIndex('WEB')
            ->setTopic($topic)
            ->setStatus($status)
            ->setDateTime(date('YmdHis', $written))
            ->setUnixTimestamp($written);
        $this->em->persist($message);
        $this->em->flush();
    }
}
