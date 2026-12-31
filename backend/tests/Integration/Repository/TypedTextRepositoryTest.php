<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\TypedTextRepository;
use App\Service\Message\TypedAddresses;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The addresses one person typed in a chat: not those of the answers, of what
 * others wrote there, of another chat, or of a text nobody vouches for.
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
        $this->write($chat, $owner, 'https://example.com/first');
        $this->write($chat, $owner, 'https://example.com/an-answer', 'OUT');
        // Written by a colleague in the owner's chat, as handing a chat over leaves it.
        $this->write($chat, $guest, 'https://example.com/from-a-colleague')->passTo((int) $owner->getId());
        $this->write($chat, $owner, 'https://example.com/second');
        $this->write($this->chat($owner), $owner, 'https://example.com/another-chat');
        $this->em->flush();

        $texts = static::getContainer()->get(TypedTextRepository::class);
        self::assertSame(['https://example.com/second', 'https://example.com/first'], $texts->latest((int) $owner->getId(), (int) $chat->getId(), 10));
        self::assertSame(['https://example.com/second'], $texts->latest((int) $owner->getId(), (int) $chat->getId(), 1));
        self::assertSame(['https://example.com/from-a-colleague'], $texts->latest((int) $guest->getId(), (int) $chat->getId(), 10));
    }

    public function testAMessageNobodyVouchesForDoesNotCount(): void
    {
        $owner = $this->person();
        $chat = $this->chat($owner);
        $this->write($chat, $owner, 'https://example.com/typed');
        $this->write($chat, $owner, 'https://example.com/from-a-mail', typed: false);
        $this->em->flush();

        self::assertSame(
            ['https://example.com/typed'],
            static::getContainer()->get(TypedTextRepository::class)->latest((int) $owner->getId(), (int) $chat->getId(), 10),
        );
    }

    private function write(Chat $chat, User $author, string $text, string $direction = 'IN', bool $typed = true): Message
    {
        $message = (new Message())->setUserId((int) $author->getId())->setChat($chat)->setChatId($chat->getId());
        $message->setTrackingId(time())->setUnixTimestamp(time())->setDateTime(date('YmdHis'))->setMessageType('WEB');
        $message->setProviderIndex('WEB')->setFile(0)->setTopic('CHAT')->setLanguage('en')->setStatus('complete');
        $message->setText($text)->setDirection($direction);
        if ($typed) {
            TypedAddresses::vouch($message);
        }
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
