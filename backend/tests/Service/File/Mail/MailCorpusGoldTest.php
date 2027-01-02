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
use App\Service\File\FileProcessor;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\File\HeicConverter;
use App\Service\File\Mail\MailFileIntake;
use App\Service\File\Mail\MailFileReader;
use App\Service\File\Mail\MailFilesConfig;
use App\Service\File\ThumbnailService;
use App\Service\File\TikaClient;
use App\Service\File\UploadOptions;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Message\MessagePreProcessor;
use App\Service\RateLimitService;
use App\Service\Stt\WhisperService;
use App\Tests\Support\StoredDocumentReadings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * G25: every mail of the corpus, read through Tika's recorded answers and
 * stored through the real FileStorageService, against its gold file.
 *
 * The answers in `Fixtures/mail/tika/` were recorded from the pinned Tika
 * image, keyed by the SHA-256 of the bytes sent. Record new gold files with
 * UPDATE_MAIL_GOLD=1 and read every line of the diff.
 */
final class MailCorpusGoldTest extends TestCase
{
    use StoredDocumentReadings;

    private const FIXTURES = __DIR__.'/../../../Fixtures/mail';
    private const TIKA = 'http://tika.test:9998';
    private const USER_ID = 7;

    private string $root;
    /** @var list<string> */
    private array $requested = [];
    /** @var list<array<string, mixed>> */
    private array $stored = [];
    private int $nextId = 100;
    /** @var array<int, File> */
    private array $byId = [];
    /** @var list<bool> */
    private array $ephemeral = [];
    private FileStorageService $storage;
    private MailFileIntake $intake;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/synaplan_mail_gold_'.bin2hex(random_bytes(4));
        mkdir($this->root, 0755, true);

        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => 'MAIL_ENABLED' === $setting ? '1' : null,
        );
        $mailFiles = new MailFilesConfig($config);
        $logger = new NullLogger();
        $this->storage = new FileStorageService(
            $this->root,
            $logger,
            new UserUploadPathBuilder(),
            new ThumbnailService($this->root, $logger),
            new HeicConverter($logger),
            $mailFiles,
        );

        $tika = new TikaClient(new MockHttpClient($this->answer(...)), $logger, self::TIKA, 5000, 0, 0, null, null);
        $uploader = $this->createStub(FileUploadService::class);
        $uploader->method('uploadBatch')->willReturnCallback($this->upload(...));
        $this->intake = new MailFileIntake(
            $mailFiles,
            new MailFileReader(new TikaMailParts($tika), $mailFiles, $logger),
            $this->storage,
            static fn (): FileUploadService => $uploader,
            $logger,
            $this->fileRepository(),
        );
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->root);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mails(): iterable
    {
        foreach (glob(self::FIXTURES.'/*.{eml,msg}', \GLOB_BRACE) ?: [] as $path) {
            yield basename($path) => [basename($path)];
        }
    }

    #[DataProvider('mails')]
    public function testG25MailMatchesGold(string $name): void
    {
        $result = $this->readMail($name);

        $goldName = pathinfo($name, \PATHINFO_FILENAME).'.gold.json';
        $gold = self::FIXTURES.'/gold/'.$goldName;
        $json = json_encode($result, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";
        $record = getenv('UPDATE_MAIL_GOLD');
        if (\is_string($record) && '' !== $record && '0' !== $record) {
            // '1' writes next to the fixtures; a directory writes there instead.
            $target = '1' === $record ? \dirname($gold) : $record;
            @mkdir($target, 0755, true);
            file_put_contents($target.'/'.$goldName, $json);
            self::markTestIncomplete('Gold recorded to '.$target.'; review it.');
        }
        self::assertFileExists($gold, 'No gold file; record it with UPDATE_MAIL_GOLD=1 and review it.');
        self::assertSame(file_get_contents($gold), $json);
    }

    #[DataProvider('mails')]
    public function testG25MailStaysInsideTheRootAndTalksOnlyToTika(string $name): void
    {
        $before = $this->tempParts();
        $this->readMail($name);

        foreach ($this->requested as $url) {
            self::assertStringStartsWith(self::TIKA.'/', $url);
        }
        foreach ($this->stored as $file) {
            $real = realpath($this->storage->getAbsolutePath((string) $file['path']));
            self::assertNotFalse($real);
            self::assertStringStartsWith(realpath($this->root).'/', $real);
            self::assertDoesNotMatchRegularExpression('/[\/\\\\]|\.\./', (string) $file['name']);
            self::assertDoesNotMatchRegularExpression('/<\s*(html|body|div|p|br|script|style|a|img|table)\b/i', (string) ($file['text'] ?? ''));
        }
        self::assertSame($before, $this->tempParts(), 'temporary parts are removed');
    }

    /**
     * A mail in a mail: both join the chat, the mail's own attachment first.
     */
    public function testG25AMailBringsEveryFileItAddedShallowFirst(): void
    {
        [$mail] = $this->extracted('13_nested_depth3.eml');

        self::assertSame(['Fwd level 2.eml', 'Fwd level 3.eml'], $this->names($this->intake->chatFiles($mail)));
    }

    public function testG25AChatTakesTenFilesOfAMailAndOnlyTheOwners(): void
    {
        [$mail] = $this->extracted('12_thirty_attachments.eml');

        $chat = $this->intake->chatFiles($mail);
        self::assertCount(MailFileIntake::CHAT_FILES, $chat);
        self::assertSame('beleg-01.txt', $chat[0]->getFileName());

        $this->byId[101]->setUserId(self::USER_ID + 1);
        self::assertSame('beleg-02.txt', $this->intake->chatFiles($mail)[0]->getFileName(), 'another owner\'s file never joins');
        $this->byId[102]->setSource('upload');
        self::assertSame('beleg-03.txt', $this->intake->chatFiles($mail)[0]->getFileName(), 'only what came from the mail joins');
    }

    /**
     * A file the chat cannot read would stop the whole turn ("couldn't read
     * any text"); an image without text still goes to the model as an image.
     */
    public function testG25OnlyWhatTheChatCanReadJoins(): void
    {
        [$mail] = $this->extracted('04_three_attachments.eml');
        self::assertCount(3, $this->stored);
        self::assertSame(['kosten.csv', 'notiz.txt'], $this->names($this->intake->chatFiles($mail)));

        [$mail] = $this->extracted('19_apple_mail.eml');
        $image = $this->intake->chatFiles($mail);
        self::assertSame(['IMG_0042.png'], $this->names($image));
        self::assertSame('', $image[0]->getFileText());
    }

    public function testG25AnIncognitoMailKeepsItsAttachmentsTemporary(): void
    {
        $this->extracted('13_nested_depth3.eml', true);
        self::assertSame([true, true], $this->ephemeral, 'the whole tree');

        $this->ephemeral = [];
        $this->extracted('04_three_attachments.eml');
        self::assertSame([false, false, false], $this->ephemeral);
    }

    /**
     * Read in a chat, the attachments join the message, so the model reads
     * their text with the mail, not only through a library search.
     */
    public function testG25AMailInAChatBringsItsAttachmentsToTheMessage(): void
    {
        [$mail] = $this->extracted('04_three_attachments.eml', false, false);
        $message = new Message();
        $message->addFile($mail);
        $this->preProcessor()->process($message);

        self::assertSame(['mail.eml', 'kosten.csv', 'notiz.txt'], $this->names($message->getFiles()->toArray()), 'the unreadable PDF stays in the library');
        self::assertStringContainsString('fliesen;1200', $message->getAllFilesText());
        self::assertStringContainsString('grundriss.pdf', $mail->getFileText());
    }

    /**
     * A mail picked from the library was read at upload. In a chat it is not
     * read again, and its stored attachments still join the message.
     */
    public function testG25AMailReadBeforeBringsItsAttachmentsToTheChat(): void
    {
        [$mail, , $text] = $this->extracted('04_three_attachments.eml');
        $mail->setFileName('mail.eml')->setFileText($text)->setStatus('vectorized');
        $stored = \count($this->stored);
        $message = new Message();
        $message->addFile($mail);

        $this->preProcessor()->process($message);

        self::assertSame(['mail.eml', 'kosten.csv', 'notiz.txt'], $this->names($message->getFiles()->toArray()));
        self::assertCount($stored, $this->stored, 'nothing is stored twice');
        self::assertStringContainsString('fliesen;1200', $message->getAllFilesText());
    }

    /**
     * @return array<string, mixed>
     */
    private function readMail(string $name): array
    {
        [, $meta, $text] = $this->extracted($name);

        return [
            'failure' => $meta['failure'] ?? null,
            'text' => $text,
            'files' => array_map(static fn (array $f): array => array_diff_key($f, ['path' => true]), $this->stored),
        ];
    }

    /**
     * @return array{0: File, 1: array<string, mixed>, 2: string} the mail, its meta and its text
     */
    private function extracted(string $name, bool $ephemeral = false, bool $read = true): array
    {
        $upload = new UploadedFile(self::FIXTURES.'/'.$name, $name, null, null, true);
        $stored = $this->storage->storeUploadedFile($this->copyOf($upload), self::USER_ID);
        self::assertTrue($stored['success'], (string) ($stored['error'] ?? ''));
        $mail = $this->file($stored, null)->setEphemeral($ephemeral);
        if (!$read) {
            $mail->setFileName('mail.eml');

            return [$mail, [], ''];
        }

        [$text, $meta] = $this->intake->extract($mail, $this->user(), 'extract', new UploadOptions());

        return [$mail, $meta, $text];
    }

    private function preProcessor(): MessagePreProcessor
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($this->user());
        $tika = new TikaClient(new MockHttpClient($this->answer(...)), new NullLogger(), self::TIKA, 5000, 0, 0, null, null);
        $processor = $this->createMock(FileProcessor::class);
        $processor->expects(self::never())->method('extractText');

        return new MessagePreProcessor(
            $this->createStub(MessageRepository::class),
            $tika,
            $this->createStub(WhisperService::class),
            $this->createStub(AiFacade::class),
            new NullLogger(),
            $this->root,
            $this->createStub(RateLimitService::class),
            $users,
            $this->storedFileText($processor),
            $this->intake,
        );
    }

    /**
     * @param list<File> $files
     *
     * @return list<string>
     */
    private function names(array $files): array
    {
        return array_map(static fn (File $file): string => $file->getFileName(), $files);
    }

    private function fileRepository(): FileRepository
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('findBy')->willReturnCallback(fn (array $by): array => array_values(array_filter(
            $this->byId,
            static fn (File $file): bool => $file->getUserId() === $by['userId'] && $file->getSource() === $by['source'] && $file->getSourceId() === $by['sourceId'],
        )));

        return $files;
    }

    /**
     * Stands in for FileUploadService::uploadBatch(): the real storage, and
     * the mail intake again for a mail inside the mail.
     *
     * @param list<UploadedFile> $files
     *
     * @return array<string, mixed>
     */
    private function upload(array $files, User $user, ?string $groupKey, string $processLevel, UploadOptions $options): array
    {
        $upload = $files[0];
        self::assertSame(MailFileIntake::SOURCE, $options->source);
        $result = $this->storage->storeUploadedFile($upload, self::USER_ID);
        if (!$result['success']) {
            return ['success' => false, 'files' => [], 'errors' => [['filename' => $upload->getClientOriginalName(), 'error' => $result['error']]]];
        }

        $this->ephemeral[] = $options->mail->ephemeral ?? false;
        $index = \count($this->stored);
        $this->stored[] = [
            'name' => $upload->getClientOriginalName(),
            'size' => $result['size'],
            'depth' => $options->mail->depth ?? 0,
            'parent' => $options->sourceId,
            'path' => $result['path'],
        ];
        $file = $this->file($result, $options->sourceId)->setEphemeral($options->mail->ephemeral ?? false);
        if (MailFilesConfig::isMailExtension((string) $result['extension'])) {
            [$text, $meta] = $this->intake->extract($file, $user, $processLevel, $options);
            $this->stored[$index]['failure'] = $meta['failure'] ?? null;
            $this->stored[$index]['text'] = $text;
            $file->setFileText($text);
        } elseif (\in_array($result['extension'], ['txt', 'csv'], true)) {
            $file->setFileText((string) file_get_contents($this->storage->getAbsolutePath((string) $result['path'])));
        }

        return ['success' => true, 'files' => [['id' => $file->getId()]], 'errors' => []];
    }

    /**
     * @param array<string, mixed> $stored
     */
    private function file(array $stored, ?string $parent): File
    {
        $file = new File();
        $file->setUserId(self::USER_ID);
        $file->setFilePath((string) $stored['path']);
        $file->setFileType((string) $stored['extension']);
        $file->setFileName((string) $stored['display_name']);
        $file->setSourceId($parent);
        if (null !== $parent) {
            $file->setSource(MailFileIntake::SOURCE);
        }
        $id = new \ReflectionProperty(File::class, 'id');
        $id->setValue($file, $this->nextId++);
        $this->byId[(int) $file->getId()] = $file;

        return $file;
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);

        return $user;
    }

    /**
     * storeUploadedFile() reads the upload; the fixture itself stays put.
     */
    private function copyOf(UploadedFile $upload): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'mailgold');
        self::assertNotFalse($copy);
        copy($upload->getPathname(), $copy);

        return new UploadedFile($copy, $upload->getClientOriginalName(), null, null, true);
    }

    /**
     * @return list<string>
     */
    private function tempParts(): array
    {
        $parts = array_merge(
            glob(sys_get_temp_dir().'/mailpart*') ?: [],
            glob(sys_get_temp_dir().'/tika*') ?: [],
        );
        sort($parts);

        return $parts;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function answer(string $method, string $url, array $options): MockResponse
    {
        $this->requested[] = $url;
        self::assertSame('PUT', $method);
        // Without it the HTTP client sends a form type, and Tika reads the mail as plain text.
        self::assertContains(
            $options['normalized_headers']['content-type'][0] ?? '',
            ['Content-Type: message/rfc822', 'Content-Type: application/vnd.ms-outlook'],
        );
        $hash = hash('sha256', self::bodyOf($options['body'] ?? ''));
        $base = self::FIXTURES.'/tika/'.$hash;
        $status = json_decode((string) file_get_contents($base.'.status.json'), true, 4, \JSON_THROW_ON_ERROR);

        if (str_ends_with($url, '/rmeta/text')) {
            return new MockResponse((string) file_get_contents($base.'.rmeta.json'), ['http_code' => (int) $status['rmeta']]);
        }
        if (str_ends_with($url, '/unpack')) {
            $zip = is_file($base.'.unpack.zip') ? (string) file_get_contents($base.'.unpack.zip') : '';

            return new MockResponse($zip, ['http_code' => (int) $status['unpack']]);
        }

        return new MockResponse('', ['http_code' => 404]);
    }

    private static function bodyOf(mixed $body): string
    {
        if (\is_string($body)) {
            return $body;
        }
        if (\is_resource($body)) {
            return (string) stream_get_contents($body);
        }
        $out = '';
        if ($body instanceof \Closure) {
            while ('' !== ($chunk = (string) $body(16384))) {
                $out .= $chunk;
            }
        }

        return $out;
    }
}
