<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Repository\TypedTextRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What one person typed in a chat: not the answers, not what others wrote
 * there, not another chat, and not a text that only came in under their name.
 */
final class TypedTextRepositoryTest extends KernelTestCase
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

        $texts = static::getContainer()->get(TypedTextRepository::class);
        self::assertSame(['second', 'first'], $texts->latest((int) $owner->getId(), (int) $chat->getId(), 10));
        self::assertSame(['second'], $texts->latest((int) $owner->getId(), (int) $chat->getId(), 1));
        self::assertSame(['from a colleague'], $texts->latest((int) $guest->getId(), (int) $chat->getId(), 10));
    }

    public function testATextThatCameInUnderThePersonsNameIsNotTheirs(): void
    {
        $owner = $this->person();
        $chat = $this->chat($owner);
        foreach (['MAIL', 'API'] as $type) {
            $this->write($chat, $owner, 'came by '.$type)->setMessageType($type);
        }
        $this->write($chat, $owner, 'a mail that started a task')->setMeta(MessageMeta::KEY_BROUGHT_TEXT, '1');
        foreach (['WEB', 'WDGT', 'WTSP', 'TGRM'] as $type) {
            $this->write($chat, $owner, 'typed in '.$type)->setMessageType($type);
        }
        $this->em->flush();

        self::assertSame(
            ['typed in TGRM', 'typed in WTSP', 'typed in WDGT', 'typed in WEB'],
            static::getContainer()->get(TypedTextRepository::class)->latest((int) $owner->getId(), (int) $chat->getId(), 10),
        );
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
