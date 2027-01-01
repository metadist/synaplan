<?php

declare(strict_types=1);

namespace App\Tests\Service\File\Mail;

use App\Entity\File;
use App\Entity\User;
use App\Plug\Extraction\Adapter\TikaMailParts;
use App\Repository\ConfigRepository;
use App\Repository\FileRepository;
use App\Service\File\FileFailure;
use App\Service\File\FileGroupSorter;
use App\Service\File\FileProcessor;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\File\HeicConverter;
use App\Service\File\Index\FileIndexer;
use App\Service\File\Index\IndexOutcome;
use App\Service\File\Mail\MailBudget;
use App\Service\File\Mail\MailFileIntake;
use App\Service\File\Mail\MailFileReader;
use App\Service\File\Mail\MailFilesConfig;
use App\Service\File\Mail\MailLineage;
use App\Service\File\Mail\ParsedMail;
use App\Service\File\ThumbnailService;
use App\Service\File\TikaClient;
use App\Service\File\UploadOptions;
use App\Service\File\UserUploadPathBuilder;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use App\Service\Usage\StorageQuotaService;
use App\Tests\Support\StoredDocumentReadings;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * G25 / G30 (mail): with `FILES.MAIL_ENABLED` off nothing changes; on, a
 * mail is read by the mail intake, and without Tika it fails with one
 * sentence instead of a silent empty file.
 */
final class MailUploadFlagTest extends TestCase
{
    use StoredDocumentReadings;

    private const FIXTURE = __DIR__.'/../../../Fixtures/mail/01_plain_text.eml';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/synaplan_mail_flag_'.bin2hex(random_bytes(4));
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->root);
    }

    public function testG25FlagOffKeepsTodaysListAndRefusesAMail(): void
    {
        $storage = $this->storage(false);

        self::assertSame(FileStorageService::getAllowedExtensions(), $storage->allowedExtensions());
        self::assertNotContains('eml', $storage->allowedExtensions());

        $result = $storage->storeUploadedFile($this->upload(), 1);
        self::assertFalse($result['success']);
        self::assertStringStartsWith('File type not allowed', (string) $result['error']);

        $check = $this->uploader($storage, false, true)->checkUpload($this->user(), 'mail.eml', 200);
        self::assertFalse($check['allowed']);
        self::assertSame('extension_not_allowed', $check['reason']);
    }

    public function testG25FlagOnAddsExactlyTheTwoMailEndings(): void
    {
        $storage = $this->storage(true);

        self::assertSame(
            [...FileStorageService::getAllowedExtensions(), 'eml', 'msg'],
            $storage->allowedExtensions(),
        );
        self::assertTrue($this->uploader($storage, true, true)->checkUpload($this->user(), 'mail.msg', 200)['allowed']);
    }

    public function testG25MailWithoutTikaFailsWithOneSentence(): void
    {
        $storage = $this->storage(true);
        $processor = $this->createMock(FileProcessor::class);
        $processor->expects(self::never())->method('extractText');

        $result = $this->uploader($storage, true, false, $processor)
            ->uploadBatch([$this->upload()], $this->user(), null, 'vectorize');

        self::assertCount(1, $result['files']);
        self::assertSame('error', $result['files'][0]['status']);
        self::assertSame(ParsedMail::NO_TIKA, $result['files'][0]['error']);
    }

    /**
     * "Make searchable" and "Describe, vectorize & sort" read a mail as a
     * mail too, not as Tika's flat text without its attachments.
     */
    public function testG25ReadingAMailAgainGoesThroughTheMailIntake(): void
    {
        $storage = $this->storage(true);
        $processor = $this->createMock(FileProcessor::class);
        $processor->expects(self::never())->method('extractText');
        $service = $this->uploader($storage, true, false, $processor);

        $mail = $this->storedMail($storage, 'uploaded', '');
        self::assertSame(ParsedMail::NO_TIKA, $service->processFile($mail, $this->user())['error']);
        self::assertSame(FileFailure::MAIL_NO_READER, $mail->getFailure(), 'the row keeps why');
        $again = $this->storedMail($storage, 'error', '');
        self::assertSame(ParsedMail::NO_TIKA, $service->reVectorize($again, $this->user(), '')['error']);
        self::assertSame([File::VECTOR_STATE_FAILED, FileFailure::MAIL_NO_READER], [$again->getVectorState(), $again->getFailure()], 'a failed retry stays failed');
        $described = $this->storedMail($storage, 'error', '');
        self::assertSame(ParsedMail::NO_TIKA, $service->describeVectorizeAndSort($described, $this->user())['error']);
        self::assertSame([File::VECTOR_STATE_FAILED, FileFailure::MAIL_NO_READER], [$described->getVectorState(), $described->getFailure()], 'the row button keeps why');
    }

    /**
     * Its text came from the mail itself; reading it again would store every
     * attachment a second time.
     */
    public function testG25DescribingAReadMailKeepsItsTextAndStoresNoAttachmentAgain(): void
    {
        $storage = $this->storage(true);
        $processor = $this->createMock(FileProcessor::class);
        $processor->expects(self::never())->method('extractText');
        $service = $this->uploader($storage, true, true, $processor, static fn (): never => throw new \LogicException('Tika was asked again'));
        $mail = $this->storedMail($storage, 'vectorized', "From: Anna\n\nDas Angebot.");

        $result = $service->describeVectorizeAndSort($mail, $this->user());

        self::assertTrue($result['success'], (string) ($result['error'] ?? ''));
        self::assertSame("From: Anna\n\nDas Angebot.", $mail->getFileText());
    }

    /**
     * An attachment of an incognito chat's mail is as temporary as the mail:
     * never a library row of its own.
     */
    public function testG25AnAttachmentIsAsTemporaryAsItsMail(): void
    {
        $persisted = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $file) use (&$persisted): void {
            $persisted[] = $file;
        });
        $service = $this->uploader($this->storage(true), true, true, null, null, $em);

        foreach ([true, false] as $ephemeral) {
            $options = new UploadOptions(source: MailFileIntake::SOURCE, sourceId: '42', mail: new MailLineage(1, new MailBudget(), $ephemeral));
            self::assertCount(1, $service->uploadBatch([$this->upload()], $this->user(), null, 'store', $options)['files']);
        }

        self::assertSame([true, false], array_map(static fn (File $file): bool => $file->isEphemeral(), $persisted));
    }

    private function storage(bool $mailOn): FileStorageService
    {
        $logger = new NullLogger();

        return new FileStorageService(
            $this->root,
            $logger,
            new UserUploadPathBuilder(),
            new ThumbnailService($this->root, $logger),
            new HeicConverter($logger),
            $this->config($mailOn),
        );
    }

    private function uploader(FileStorageService $storage, bool $mailOn, bool $tikaOn, ?FileProcessor $processor = null, ?\Closure $tikaAnswer = null, ?EntityManagerInterface $em = null): FileUploadService
    {
        $logger = new NullLogger();
        $config = $this->config($mailOn);
        $tika = new TikaClient(new MockHttpClient($tikaAnswer), $logger, $tikaOn ? 'http://tika.test:9998' : 'disabled', 1000, 0, 0, null, null);
        $rateLimit = $this->createStub(RateLimitService::class);
        $rateLimit->method('checkLimit')->willReturn(['allowed' => true, 'used' => 0, 'limit' => 100]);
        $quota = $this->createStub(StorageQuotaService::class);
        $quota->method('getRemainingStorage')->willReturn(1_000_000);
        $indexer = $this->createStub(FileIndexer::class);
        $indexer->method('index')->willReturnCallback(static function (File $file): IndexOutcome {
            $file->markVectorized();

            return IndexOutcome::done(1, '', 'mariadb');
        });

        $box = new class {
            public ?FileUploadService $service = null;
        };
        $intake = new MailFileIntake(
            $config,
            new MailFileReader(new TikaMailParts($tika), $config, $logger),
            $storage,
            static fn (): FileUploadService => $box->service ?? throw new \LogicException('uploader not built'),
            $logger,
            $this->createStub(FileRepository::class),
        );

        $box->service = new FileUploadService(
            $storage,
            $this->storedFileText($processor ?? $this->createStub(FileProcessor::class), $em, $intake),
            $indexer,
            $this->createStub(VectorStorageFacade::class),
            $quota,
            $rateLimit,
            $this->createStub(FileGroupSorter::class),
            $this->createStub(FileRepository::class),
            $em ?? $this->createStub(EntityManagerInterface::class),
            $logger,
        );

        return $box->service;
    }

    private function storedMail(FileStorageService $storage, string $status, string $text): File
    {
        $stored = $storage->storeUploadedFile($this->upload(), 1);
        self::assertTrue($stored['success']);
        $file = new File();
        $file->setUserId(1);
        $file->setFilePath((string) $stored['path']);
        $file->setFileType('eml');
        $file->setFileName('mail.eml');
        $file->setStatus($status);
        $file->setFileText($text);
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 42);

        return $file;
    }

    private function config(bool $mailOn): MailFilesConfig
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => 'MAIL_ENABLED' === $setting ? ($mailOn ? '1' : '0') : null,
        );

        return new MailFilesConfig($repository);
    }

    private function upload(): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'mailflag');
        self::assertNotFalse($copy);
        copy(self::FIXTURE, $copy);

        return new UploadedFile($copy, 'mail.eml', 'message/rfc822', null, true);
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(1);

        return $user;
    }
}
