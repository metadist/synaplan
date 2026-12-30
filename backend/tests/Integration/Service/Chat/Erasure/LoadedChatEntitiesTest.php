<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Erasure;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\Project;
use App\Entity\User;
use App\Service\Chat\ChatDeletionService;
use App\Service\Iam\UserDeletionService;
use App\Service\Project\ProjectService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A chat is deleted by queries, and the request has loaded it before, with its
 * messages and files. What is loaded must neither bring something back on the
 * next flush nor be found any more.
 */
final class LoadedChatEntitiesTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private User $owner;
    private User $other;
    private Chat $chat;
    private Message $message;
    private File $file;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->owner = $this->newUser('chat-loaded');
        $this->other = $this->newUser('chat-loaded-other');
        $project = $this->newProject($this->owner);
        $this->chat = (new Chat())->setUserId((int) $this->owner->getId())->setTitle('Holiday')->setSource('web')->setProjectId((int) $project->getId());
        $this->em->persist($this->chat);
        $this->message = $this->message($this->owner);
        $this->file($this->owner, $this->message);
        $this->file = $this->file($this->other, $this->message($this->other));
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    /**
     * @return iterable<string, array{\Closure(self): void}>
     */
    public static function waysToDelete(): iterable
    {
        yield 'the chat' => [static fn (self $test) => static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $test->owner->getId(), $test->chat)];
        yield 'the project with its chats' => [static function (self $test): void {
            $project = static::getContainer()->get('doctrine')->getRepository(Project::class)->find($test->chat->getProjectId());
            static::getContainer()->get(ProjectService::class)->delete($project, ProjectService::CHATS_DELETE);
        }];
        yield 'the account' => [static fn (self $test) => static::getContainer()->get(UserDeletionService::class)->deleteUser($test->owner)];
    }

    /**
     * @param \Closure(self): void $delete
     */
    #[DataProvider('waysToDelete')]
    public function testNothingThatWasLoadedIsWrittenBack(\Closure $delete): void
    {
        $chatId = (int) $this->chat->getId();
        $messageId = (int) $this->message->getId();
        $this->chat->setTitle('Changed before');
        $this->message->setText('Changed before');

        $delete($this);
        $this->chat->setTitle('Changed after');
        $this->message->setText('Changed after')->setMeta('changed', 'after');
        $this->file->setFileName('renamed.pdf');
        $this->em->flush();

        self::assertNull($this->em->find(Chat::class, $chatId));
        self::assertNull($this->em->find(Message::class, $messageId));
        self::assertSame([0, 0, 0], array_map(
            fn (string $sql): int => (int) $this->em->getConnection()->fetchOne($sql, [$chatId]),
            ['SELECT COUNT(*) FROM BCHATS WHERE BID = ?', 'SELECT COUNT(*) FROM BMESSAGES WHERE BCHATID = ?', "SELECT COUNT(*) FROM BMESSAGEMETA WHERE BMETAKEY = 'changed' AND 0 < ?"],
        ));
        self::assertSame(
            ['BFILENAME' => 'renamed.pdf', 'BMESSAGEID' => null],
            $this->em->getConnection()->fetchAssociative('SELECT BFILENAME, BMESSAGEID FROM BFILES WHERE BID = ?', [$this->file->getId()]),
            'The file of somebody else stays, and a change to it is written without the old link.',
        );
    }

    /** Only the row that names a message was loaded: Doctrine then holds an object for the message that is still empty. */
    public function testAMessageThatWasNeverReadIsForgottenToo(): void
    {
        $this->message->setMeta('language', 'en');
        $this->em->flush();
        $chatId = (int) $this->chat->getId();
        $messageId = (int) $this->message->getId();
        $this->em->clear();
        $meta = $this->em->getRepository(MessageMeta::class)->findOneBy(['messageId' => $messageId]);
        self::assertNotNull($meta);
        $chat = $this->em->find(Chat::class, $chatId);
        self::assertNotNull($chat);

        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $this->owner->getId(), $chat);

        self::assertFalse($this->em->contains($meta));
        self::assertNull($this->em->find(Chat::class, $chatId));
        self::assertNull($this->em->find(Message::class, $messageId));
    }

    private function message(User $author): Message
    {
        $message = (new Message())
            ->setUserId($this->chat->getUserId())
            ->setChat($this->chat)
            ->setTrackingId(time())
            ->setProviderIndex('test')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setDirection('IN')
            ->setStatus('complete')
            ->setText('Look at this');
        if ($author !== $this->owner) {
            $message->setAuthorId((int) $author->getId());
        }
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function file(User $owner, Message $message): File
    {
        $file = (new File())
            ->setUserId((int) $owner->getId())
            ->setFilePath('')
            ->setFileType('pdf')
            ->setFileName('plan.pdf')
            ->setFileSize(4)
            ->setFileMime('application/pdf')
            ->setMessageId($message->getId())
            ->setStatus('uploaded');
        $message->addFile($file);
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }
}
