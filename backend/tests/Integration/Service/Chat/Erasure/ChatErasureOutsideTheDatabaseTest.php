<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Erasure;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Repository\DeletedMessageFiles;
use App\Service\Chat\ChatDeletionService;
use App\Service\Iam\UserDeletionService;
use App\Service\Media\SpokenReply;
use App\Service\Message\ConversationSummaryService;
use App\Tests\Trait\InterceptsSqlTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * What a chat has on the disk and in the cache. Files are library content
 * that happened to enter through a chat, so they stay (#1826). What belongs
 * to the conversation alone goes, but only once the rows are gone: a rollback
 * cannot bring a file back.
 */
final class ChatErasureOutsideTheDatabaseTest extends KernelTestCase
{
    use InterceptsSqlTrait;
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private User $owner;
    private Chat $chat;
    private Message $message;
    private string $uploads;
    /** The folder of this test below the uploads. */
    private string $folder;
    /** @var list<int> */
    private array $evicted = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $summaries = $this->createStub(ConversationSummaryService::class);
        $summaries->method('evictCached')->willReturnCallback(function (array $chatIds): void {
            $this->evicted = [...$this->evicted, ...$chatIds];
        });
        static::getContainer()->set(ConversationSummaryService::class, $summaries);

        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->uploads = (string) static::getContainer()->getParameter('app.upload_dir');
        $this->folder = 'chat-erasure-'.bin2hex(random_bytes(4));
        $this->owner = $this->newUser('chat-erasure-files');
        $this->chat = (new Chat())->setUserId((int) $this->owner->getId())->setTitle('Holiday')->setSource('web');
        $this->em->persist($this->chat);
        $this->message = $this->message('');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->uploads.'/'.$this->folder);
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function waysToAFile(): iterable
    {
        yield 'uploaded for the message' => [true];
        yield 'attached to the message, as generated documents are' => [false];
    }

    #[DataProvider('waysToAFile')]
    public function testAFileOfTheLibraryLeavesTheMessageAndStays(bool $uploaded): void
    {
        $file = $this->file('plan.pdf', $uploaded, sessionOnly: false);

        $this->delete();

        self::assertSame(
            [['BUSERID' => $this->owner->getId(), 'BMESSAGEID' => null, 'ATTACHED' => 0]],
            $this->em->getConnection()->fetchAllAssociative('SELECT f.BUSERID, f.BMESSAGEID, (SELECT COUNT(*) FROM BMESSAGE_FILE_ATTACHMENTS a WHERE a.BFILEID = f.BID) AS ATTACHED FROM BFILES f WHERE f.BID = ?', [$file->getId()]),
        );
        self::assertFileExists($this->path('plan.pdf'));
    }

    #[DataProvider('waysToAFile')]
    public function testAFileOfAnIncognitoSessionGoes(bool $uploaded): void
    {
        $file = $this->file('scan.png', $uploaded, sessionOnly: true);

        $this->delete();

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BFILES WHERE BID = ?', [$file->getId()]));
        self::assertFileDoesNotExist($this->path('scan.png'));
    }

    /** Its row in a project goes with it, as with every file that is deleted. */
    public function testAFileOfAnIncognitoSessionLeavesItsProject(): void
    {
        $file = $this->file('scan.png', uploaded: true, sessionOnly: true);
        $this->em->persist(new ProjectFile((int) $file->getId(), (int) $this->newProject($this->owner)->getId(), ProjectFile::ORIGIN_UPLOAD, (int) $this->owner->getId()));
        $this->em->flush();

        $this->delete();

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BPROJECTFILES WHERE BFILEID = ?', [$file->getId()]));
    }

    #[DataProvider('waysToDelete')]
    public function testAStoredFileThatOnlyTheDeletedMessagesNameGoes(bool $withTheAccount): void
    {
        $path = $this->store('voice.ogg');
        $this->message($path);
        $this->message('/'.$path);

        $withTheAccount ? $this->deleteTheAccount() : $this->delete();

        self::assertFileDoesNotExist($this->path('voice.ogg'));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function waysToDelete(): iterable
    {
        yield 'the chat' => [false];
        yield 'the account' => [true];
    }

    /**
     * A file that is gone cannot be brought back, so it stays as soon as
     * anybody still has it, however the row writes it down.
     *
     * @return iterable<string, array{bool, bool, string}>
     */
    public static function whoStillHasIt(): iterable
    {
        foreach (['the chat' => false, 'the account' => true] as $deleted => $withTheAccount) {
            foreach (['a file' => true, 'a message' => false] as $row => $isFile) {
                foreach (['as a path' => '', 'as an address' => '/api/v1/files/uploads/', 'as an address with a host' => 'https://chat.example/api/v1/files/uploads/', 'as a path on the server' => '/var/www/backend/var/uploads/'] as $form => $prefix) {
                    yield $deleted.' goes, '.$row.' of somebody else names it '.$form => [$withTheAccount, $isFile, $prefix];
                }
            }
        }
    }

    #[DataProvider('whoStillHasIt')]
    public function testAStoredFileThatSomebodyStillHasStays(bool $withTheAccount, bool $isFile, string $prefix): void
    {
        $path = $this->store('voice.ogg');
        $this->message($path);
        $other = $this->newUser('chat-erasure-other');
        if ($isFile) {
            $this->file('voice.ogg', uploaded: null, sessionOnly: false, owner: $other)->setFilePath($prefix.$path);
        } else {
            $chat = (new Chat())->setUserId((int) $other->getId())->setTitle('Theirs')->setSource('web');
            $this->em->persist($chat);
            $this->message($prefix.$path, $chat);
        }
        $this->em->flush();

        $withTheAccount ? $this->deleteTheAccount() : $this->delete();

        self::assertFileExists($this->path('voice.ogg'));
    }

    /** Generated media is named by the message and has a row in the library, which nothing ties to the message. */
    public function testAStoredFileTheirOwnLibraryHasStays(): void
    {
        $this->file('picture.png', uploaded: null, sessionOnly: false);
        $this->message($this->folder.'/picture.png');

        $this->delete();

        self::assertFileExists($this->path('picture.png'));
    }

    /** The database takes both names for the same, the disk does not. */
    public function testANameThatDiffersInItsCaseIsAnotherFile(): void
    {
        $other = (new Chat())->setUserId((int) $this->owner->getId())->setTitle('Another')->setSource('web');
        $this->em->persist($other);
        $this->message($this->store('Voice.ogg'));
        $this->message($this->store('voice.ogg'), $other);
        $this->message($this->folder.'/VOICE.ogg', $other);

        $this->delete();

        self::assertFileDoesNotExist($this->path('Voice.ogg'));
        self::assertFileExists($this->path('voice.ogg'));
    }

    public function testAFileThatIsNamedInTwoSpellingsStays(): void
    {
        $other = (new Chat())->setUserId((int) $this->owner->getId())->setTitle('Another')->setSource('web');
        $this->em->persist($other);
        $this->message($this->store('voice.ogg'));
        $this->message($this->folder.'/VOICE.ogg', $other);
        $this->message($this->folder.'/voice.ogg', $other);

        $this->delete();

        self::assertFileExists($this->path('voice.ogg'));
    }

    /** The same name in another folder is another file. */
    public function testAFileOfTheSameNameElsewhereDoesNotKeepIt(): void
    {
        $other = (new Chat())->setUserId((int) $this->owner->getId())->setTitle('Another')->setSource('web');
        $this->em->persist($other);
        $this->message($this->store('voice.ogg'));
        $this->message('elsewhere/voice.ogg', $other);

        $this->delete();

        self::assertFileDoesNotExist($this->path('voice.ogg'));
    }

    /** What stands in the column and is no path below the uploads is not even looked for. */
    public function testOnlyPathsBelowTheUploadsAreLookedFor(): void
    {
        $messageIds = array_map(fn (string $value): int => (int) $this->message($value)->getId(), [
            'a/plan.pdf',
            '/a/v1..2.pdf',
            '../a/out.pdf',
            'a/../../out.pdf',
            '/api/v1/files/uploads/a/voice.ogg',
            'https://pictures.example/a/picture.png',
            'data:image/png;base64,iVBORw0KGgo=',
            'a/'.str_repeat('x', 253).'.pdf',
        ]);

        self::assertSame(
            ['a/plan.pdf', 'a/v1..2.pdf'],
            static::getContainer()->get(DeletedMessageFiles::class)->pathsOutsideTheLibrary([(int) $this->owner->getId()], $messageIds, []),
        );
    }

    #[DataProvider('waysToDelete')]
    public function testTheAudioOfASpokenReplyGoes(bool $withTheAccount): void
    {
        $this->spokenReply($this->store('tts_1.mp3'));

        $withTheAccount ? $this->deleteTheAccount() : $this->delete();

        self::assertFileDoesNotExist($this->path('tts_1.mp3'));
    }

    /**
     * Audio somebody ordered has the same kind of name, the same type and the
     * same address on its message. It is a file of the person, also when its
     * entry in the library is missing.
     */
    public function testOrderedAudioWithoutAnEntryInTheLibraryStays(): void
    {
        $this->message('/api/v1/files/uploads/'.$this->store('tts_1.mp3'))->setFileType('audio');
        $this->em->flush();

        $this->delete();

        self::assertFileExists($this->path('tts_1.mp3'));
    }

    public function testTheAudioOfASpokenReplyStaysWhileALibraryHasIt(): void
    {
        $this->file('tts_1.mp3', uploaded: null, sessionOnly: false, owner: $this->newUser('chat-erasure-other'));
        $this->spokenReply($this->folder.'/tts_1.mp3');

        $this->delete();

        self::assertFileExists($this->path('tts_1.mp3'));
    }

    public function testTheAudioOfASpokenReplyStaysWhileAnotherMessageNamesIt(): void
    {
        $other = (new Chat())->setUserId((int) $this->owner->getId())->setTitle('Another')->setSource('web');
        $this->em->persist($other);
        $this->spokenReply($this->store('tts_1.mp3'));
        $this->message($this->folder.'/tts_1.mp3', $other);

        $this->delete();

        self::assertFileExists($this->path('tts_1.mp3'));
    }

    /** After the reply was read aloud, its message can get another file: then the mark says nothing about that one. */
    public function testOnlyAudioBelowTheUploadsIsTakenForASpokenReply(): void
    {
        $messageIds = [];
        foreach ([
            ['/api/v1/files/uploads/a/tts_1.mp3', 'audio'],
            ['/api/v1/files/uploads/a/clip.mp4', 'video'],
            ['/api/v1/files/uploads/../a/tts_2.mp3', 'audio'],
            ['/api/v1/files/uploads//etc/tts_3.mp3', 'audio'],
            ['/api/v1/files/uploads/', 'audio'],
            ['a/voice.ogg', 'audio'],
            ['https://sounds.example/api/v1/files/uploads/a/tts_4.mp3', 'audio'],
        ] as [$address, $type]) {
            $messageIds[] = (int) $this->message($address)->setFileType($type)->setMeta(MessageMeta::KEY_SPOKEN_BY, 'piper')->getId();
        }
        $this->em->flush();

        self::assertSame(['a/tts_1.mp3'], static::getContainer()->get(DeletedMessageFiles::class)->spokenReplies($messageIds));
    }

    public function testThePreviewPictureOfThePublicLinkAndTheCachedSummaryGo(): void
    {
        $chatId = (int) $this->chat->getId();
        $this->chat->setOgImagePath($this->store('preview.png'));
        $this->em->flush();

        $this->delete();

        self::assertFileDoesNotExist($this->path('preview.png'));
        self::assertSame([$chatId], $this->evicted);
    }

    public function testNothingGoesWhenTheDeletionFails(): void
    {
        $this->file('scan.png', uploaded: true, sessionOnly: true);
        $this->message($this->store('voice.ogg'));
        $this->spokenReply($this->store('tts_1.mp3'));
        $this->chat->setOgImagePath($this->store('preview.png'));
        $this->em->flush();
        $this->refuseSqlOnce('/^DELETE FROM BCHATS /');

        try {
            $this->delete();
            self::fail('The failure is reported.');
        } catch (\RuntimeException $e) {
            self::assertSame('refused', $e->getMessage());
        }

        foreach (['scan.png', 'voice.ogg', 'tts_1.mp3', 'preview.png'] as $name) {
            self::assertFileExists($this->path($name));
        }
        self::assertSame([], $this->evicted);
    }

    private function delete(): void
    {
        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $this->owner->getId(), $this->chat);
    }

    private function deleteTheAccount(): void
    {
        static::getContainer()->get(UserDeletionService::class)->deleteUser($this->owner);
    }

    private function message(string $filePath, ?Chat $chat = null): Message
    {
        $chat ??= $this->chat;
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setTrackingId(time())
            ->setProviderIndex('test')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setDirection('IN')
            ->setStatus('complete')
            ->setText('Look at this')
            ->setFilePath($filePath);
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    /** As the web chat, WhatsApp and mail store it. */
    private function spokenReply(string $path): void
    {
        SpokenReply::of(['relativePath' => $path, 'provider' => 'piper'])->attachTo($this->message(''));
        $this->em->flush();
    }

    /**
     * @param bool|null $uploaded null: nothing ties the file to the message
     */
    private function file(string $name, ?bool $uploaded, bool $sessionOnly, ?User $owner = null): File
    {
        $file = (new File())
            ->setUserId((int) ($owner ?? $this->owner)->getId())
            ->setFilePath($this->store($name))
            ->setFileType(pathinfo($name, \PATHINFO_EXTENSION))
            ->setFileName($name)
            ->setFileSize(4)
            ->setFileMime('application/octet-stream')
            ->setEphemeral($sessionOnly)
            ->setStatus('uploaded');
        if (true === $uploaded) {
            $file->setMessageId($this->message->getId());
        } elseif (false === $uploaded) {
            $this->message->addFile($file);
        }
        $this->em->persist($file);
        $this->em->flush();

        return $file;
    }

    private function store(string $name): string
    {
        (new Filesystem())->dumpFile($this->path($name), 'data');

        return $this->folder.'/'.$name;
    }

    private function path(string $name): string
    {
        return $this->uploads.'/'.$this->folder.'/'.$name;
    }
}
