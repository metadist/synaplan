<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\MessageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What one person wrote in a chat: not the answers, not what others wrote
 * there, not another chat.
 */
final class MessageLatestTextsTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        parent::tearDown();
    }

    public function testOnlyThePersonsOwnTextsOfTheChatNewestFirst(): void
    {
        $owner = $this->person();
        $guest = $this->person();
        $chat = $this->chat($owner);
        $this->write($chat, $owner, 'first');
        $this->write($chat, $owner, 'an answer', 'OUT');
        // Written by a colleague in the owner's chat, as handing a chat over leaves it.
        $this->write($chat, $guest, 'from a colleague')->passTo((int) $owner->getId());
        $this->write($chat, $owner, 'second');
        $this->write($this->chat($owner), $owner, 'another chat');
        $this->em->flush();

        $messages = static::getContainer()->get(MessageRepository::class);
        self::assertSame(['second', 'first'], $messages->findLatestTextsOf((int) $owner->getId(), (int) $chat->getId(), 10));
        self::assertSame(['second'], $messages->findLatestTextsOf((int) $owner->getId(), (int) $chat->getId(), 1));
        self::assertSame(['from a colleague'], $messages->findLatestTextsOf((int) $guest->getId(), (int) $chat->getId(), 10));
    }

    private function write(Chat $chat, User $author, string $text, string $direction = 'IN'): Message
    {
        $message = (new Message())->setUserId((int) $author->getId())->setChat($chat)->setChatId($chat->getId());
        $message->setTrackingId(time())->setUnixTimestamp(time())->setDateTime(date('YmdHis'))->setMessageType('WEB');
        $message->setProviderIndex('WEB')->setFile(0)->setTopic('CHAT')->setLanguage('en')->setStatus('complete');
        $message->setText($text)->setDirection($direction);
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function chat(User $owner): Chat
    {
        $chat = (new Chat())->setUserId((int) $owner->getId())->setTitle('Pictures');
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function person(): User
    {
        $user = (new User())->setMail('latest-texts-'.uniqid().'@synaplan.internal')->setType('WEB')->setProviderId('lt-'.uniqid())->setUserLevel('PRO');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
