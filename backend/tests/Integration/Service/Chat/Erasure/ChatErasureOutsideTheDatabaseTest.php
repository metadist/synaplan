<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Erasure;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Service\Chat\ChatDeletionService;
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

    public function testAStoredFileThatOnlyTheMessageNamesGoes(): void
    {
        $this->message($this->store('voice.ogg'));

        $this->delete();

        self::assertFileDoesNotExist($this->path('voice.ogg'));
    }

    /** Generated media is named by the message and has a row in the library, which nothing ties to the message. */
    public function testAStoredFileTheLibraryHasTooStays(): void
    {
        $this->file('picture.png', uploaded: null, sessionOnly: false);
        $this->message($this->folder.'/picture.png');

        $this->delete();

        self::assertFileExists($this->path('picture.png'));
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
        $this->chat->setOgImagePath($this->store('preview.png'));
        $this->em->flush();
        $this->refuseSqlOnce('/^DELETE FROM BCHATS /');

        try {
            $this->delete();
            self::fail('The failure is reported.');
        } catch (\RuntimeException $e) {
            self::assertSame('refused', $e->getMessage());
        }

        foreach (['scan.png', 'voice.ogg', 'preview.png'] as $name) {
            self::assertFileExists($this->path($name));
        }
        self::assertSame([], $this->evicted);
    }

    private function delete(): void
    {
        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $this->owner->getId(), $this->chat);
    }

    private function message(string $filePath): Message
    {
        $message = (new Message())
            ->setUserId((int) $this->owner->getId())
            ->setChat($this->chat)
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

    /**
     * @param bool|null $uploaded null: nothing ties the file to the message
     */
    private function file(string $name, ?bool $uploaded, bool $sessionOnly): File
    {
        $file = (new File())
            ->setUserId((int) $this->owner->getId())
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
