<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Service\Iam\ConversationCopyService;
use App\Service\Media\SpokenReply;
use App\Service\RAG\RagScopeResolver;
use App\Tests\Support\ChatOfOnePerson;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class ConversationCopyServiceTest extends TestCase
{
    public function testCopyCreatesOwnedChatAndDoesNotLoadOwnerFilesAsNewRows(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $messages = $this->createMock(MessageRepository::class);
        $files = $this->createMock(FileRepository::class);

        $source = new Chat();
        $source->setUserId(1);
        $source->setTitle('Playbook');

        $original = new Message();
        $original->setUserId(1);
        $original->setTrackingId(10);
        $original->setText('hello');
        $original->setFile(0);

        $messages->method('findBy')->willReturn([$original]);
        $files->expects(self::never())->method('find');
        $files->method('findBy')->willReturn([]);

        $persisted = [];
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        $em->method('flush');

        $service = new ConversationCopyService($em, $messages, $files, ChatOfOnePerson::shared());
        $member = $this->createMock(User::class);
        $member->method('getId')->willReturn(7);

        $copy = $service->copyForUser($source, $member);

        self::assertSame(7, $copy->getUserId());
        self::assertSame('Playbook', $copy->getTitle());
        self::assertFalse($copy->isPublic());
        self::assertNotSame($source, $copy);
        $copiedMessages = array_filter($persisted, static fn (object $e): bool => $e instanceof Message);
        self::assertCount(1, $copiedMessages);
        $copied = array_values($copiedMessages)[0];
        self::assertSame(7, $copied->getUserId());
        self::assertSame('hello', $copied->getText());
        self::assertNull($copied->getMeta(RagScopeResolver::SHARED_FILE_REF));
    }

    /**
     * The copy belongs to somebody else. A stored file it named would stay
     * when the original is deleted, and go when the copy is.
     */
    public function testACopyNamesNoStoredFileOfTheOriginal(): void
    {
        $spoken = (new Message())->setUserId(1)->setTrackingId(10)->setDirection('OUT')->setText('Two metres.');
        SpokenReply::of(['relativePath' => '1/tts_1.mp3', 'provider' => 'piper'])->attachTo($spoken);
        $uploaded = (new Message())->setUserId(1)->setTrackingId(11)->setDirection('IN')->setText('Here.')->setFile(1)->setFilePath('1/plan.pdf')->setFileType('pdf');
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findBy')->willReturn([$spoken, $uploaded]);
        $files = $this->createStub(FileRepository::class);
        $files->method('findBy')->willReturn([]);
        $copied = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$copied): void {
            if ($entity instanceof Message) {
                $copied[] = [$entity->getFilePath(), $entity->getMeta(MessageMeta::KEY_SPOKEN_BY)];
            }
        });
        $member = $this->createStub(User::class);
        $member->method('getId')->willReturn(7);

        (new ConversationCopyService($em, $messages, $files, ChatOfOnePerson::shared()))->copyForUser((new Chat())->setUserId(1)->setTitle('Measures'), $member);

        self::assertSame([['', null], ['', null]], $copied);
    }

    public function testACopyIsWrittenByNobodyButItsNewAccount(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $messages = $this->createStub(MessageRepository::class);
        $files = $this->createStub(FileRepository::class);

        $source = (new Chat())->setUserId(1)->setTitle('Written together');
        $original = (new Message())->setUserId(1)->setAuthorId(3)->setTrackingId(10)->setDirection('IN')->setText('Two metres.')->setFile(0);
        self::assertSame([3, 3], [$original->authorId(), Message::personOf($original)]);

        $messages->method('findBy')->willReturn([$original]);
        $files->method('findBy')->willReturn([]);
        $persisted = [];
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        $member = $this->createStub(User::class);
        $member->method('getId')->willReturn(7);
        (new ConversationCopyService($em, $messages, $files, ChatOfOnePerson::shared()))->copyForUser($source, $member);

        $copied = array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof Message));
        self::assertCount(1, $copied);
        self::assertSame(
            [7, 7, 7],
            [$copied[0]->getUserId(), $copied[0]->authorId(), Message::personOf($copied[0])],
            'the copy holds no user id of the chat it came from, and a turn on it runs for its new account',
        );
    }

    /** The copy is a chat of one person, and their memory learns from it: only from what they wrote themself. */
    public function testWhatOthersWroteStaysOutOfTheMemoryOfWhoeverCopiesTheChat(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $messages = $this->createStub(MessageRepository::class);
        $files = $this->createStub(FileRepository::class);
        $row = static fn (string $direction, ?int $person): Message => (new Message())->setUserId(1)->setAuthorId($person)->setTrackingId(10)->setDirection($direction)->setText('Two metres.')->setFile(0);
        $messages->method('findBy')->willReturn([$row('IN', null), $row('OUT', null), $row('IN', 3), $row('IN', 7), $row('OUT', 7)]);
        $files->method('findBy')->willReturn([]);
        $persisted = [];
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        $member = $this->createStub(User::class);
        $member->method('getId')->willReturn(7);
        (new ConversationCopyService($em, $messages, $files, ChatOfOnePerson::shared()))->copyForUser((new Chat())->setUserId(1)->setTitle('Written together'), $member);

        $copied = array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof Message));
        self::assertSame(['0', '0', '0', null, null], array_map(static fn (Message $m): ?string => $m->getMeta(MessageMeta::KEY_PROJECT), $copied));
        self::assertSame(['1', null, '1', null, null], array_map(static fn (Message $m): ?string => $m->getMeta(MessageMeta::KEY_BROUGHT_TEXT), $copied), 'nor do they count as typed by the new owner');
    }

    public function testCopyStripsOwnerMemoryReferencesFromMessageText(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $messages = $this->createMock(MessageRepository::class);
        $files = $this->createMock(FileRepository::class);

        $source = new Chat();
        $source->setUserId(1);
        $source->setTitle('Shared');

        $original = new Message();
        $original->setUserId(1);
        $original->setTrackingId(10);
        $original->setText('after work [Memory:1785496054423666] keep this');
        $original->setFile(0);

        $messages->method('findBy')->willReturn([$original]);
        $files->method('findBy')->willReturn([]);

        $persisted = [];
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        $em->method('flush');

        $service = new ConversationCopyService($em, $messages, $files, ChatOfOnePerson::shared());
        $member = $this->createMock(User::class);
        $member->method('getId')->willReturn(7);

        $service->copyForUser($source, $member);

        $copiedMessages = array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof Message));
        self::assertCount(1, $copiedMessages);
        self::assertSame('after work keep this', $copiedMessages[0]->getText());
        self::assertStringNotContainsString('[Memory:', $copiedMessages[0]->getText());
    }
}
