<?php

declare(strict_types=1);

namespace App\Tests\Service\File\Mail;

use App\AI\Service\AiFacade;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Plug\Extraction\Adapter\TikaMailParts;
use App\Repository\ConfigRepository;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\File\FileFailure;
use App\Service\File\FileProcessor;
use App\Service\File\FileStorageService;
use App\Service\File\HeicConverter;
use App\Service\File\Mail\MailFileIntake;
use App\Service\File\Mail\MailFileReader;
use App\Service\File\Mail\MailFilesConfig;
use App\Service\File\ThumbnailService;
use App\Service\File\TikaClient;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Message\MessagePreProcessor;
use App\Service\RateLimitService;
use App\Service\Stt\WhisperService;
use App\Tests\Support\StoredDocumentReadings;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * G25: a mail attached in a chat is read like an uploaded one, by the mail
 * intake, not left unread or flattened by the document path.
 */
final class MailChatAttachmentTest extends TestCase
{
    use StoredDocumentReadings;

    private const FIXTURE = __DIR__.'/../../../Fixtures/mail/01_plain_text.eml';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/synaplan_mail_chat_'.bin2hex(random_bytes(4));
        mkdir($this->root, 0755, true);
        copy(self::FIXTURE, $this->root.'/mail.eml');
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->root);
    }

    public function testG25AMailAttachedInAChatIsReadByTheMailIntake(): void
    {
        $processor = $this->createMock(FileProcessor::class);
        $processor->expects(self::never())->method('extractText');
        $file = $this->chatMail();

        $this->preProcessor($processor)->process($this->messageWith($file));

        // Tika is off here, so the intake ends the mail with its sentence.
        self::assertSame('error', $file->getStatus());
        self::assertSame('', $file->getFileText());
        self::assertSame(FileFailure::MAIL_NO_READER, $file->getFailure());
    }

    private function preProcessor(FileProcessor $processor): MessagePreProcessor
    {
        $logger = new NullLogger();
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => 'MAIL_ENABLED' === $setting ? '1' : null,
        );
        $config = new MailFilesConfig($repository);
        $storage = new FileStorageService(
            $this->root,
            $logger,
            new UserUploadPathBuilder(),
            new ThumbnailService($this->root, $logger),
            new HeicConverter($logger),
            $config,
        );
        $tika = new TikaClient(new MockHttpClient(), $logger, 'disabled', 1000, 0, 0, null, null);
        $intake = new MailFileIntake(
            $config,
            new MailFileReader(new TikaMailParts($tika), $config, $logger),
            $storage,
            static fn (): never => throw new \LogicException('no attachment to store'),
            $logger,
            $this->createStub(FileRepository::class),
        );
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($this->createStub(User::class));

        return new MessagePreProcessor(
            $this->createStub(MessageRepository::class),
            $tika,
            $this->createStub(WhisperService::class),
            $this->createStub(AiFacade::class),
            $logger,
            $this->root,
            $this->createStub(RateLimitService::class),
            $users,
            $this->storedFileText($processor),
            $intake,
        );
    }

    private function chatMail(): File
    {
        $file = new File();
        $file->setUserId(1);
        $file->setFilePath('mail.eml');
        $file->setFileType('eml');
        $file->setFileName('mail.eml');
        $file->setFileSize((int) filesize(self::FIXTURE));
        $file->setStatus('uploaded');
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 9);

        return $file;
    }

    private function messageWith(File $file): Message
    {
        $message = $this->createStub(Message::class);
        $message->method('getFile')->willReturn(0);
        $message->method('getFilePath')->willReturn('');
        $message->method('getFiles')->willReturn(new ArrayCollection([$file]));
        $message->method('getUserId')->willReturn(1);

        return $message;
    }
}
