<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Wopi;

use App\Entity\File;
use App\Message\ReadEditedFileMessage;
use App\MessageHandler\ReadEditedFileMessageHandler;
use App\Model\EditedFileMark;
use App\Repository\FileRepository;
use App\Service\File\FileProcessor;
use App\Service\File\Index\FileIndexer;
use App\Service\File\Index\IndexOutcome;
use App\Service\File\Index\IndexRequest;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\File\Office\EditedFileMarks;
use App\Service\File\Office\OfficeConverterClient;
use App\Service\Multitask\Execution\InputFileText;
use App\Service\Office\Wopi\EditedFileQueue;
use App\Service\Office\Wopi\EditedFileReader;
use App\Service\Office\Wopi\WopiFileUpdate;
use App\Service\Office\Wopi\WopiLockStore;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\Usage\StorageQuotaService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class EditedFileReaderTest extends TestCase
{
    private const ABANDONED = 1860;

    private File $file;
    private WopiLockStore $locks;
    private EditedFileMarks $marks;

    /** @var list<string> what happened to the file, in this order */
    private array $done = [];

    /** @var array{string, array<string, mixed>}|\Throwable what the readers say */
    private array|\Throwable $content = ['What it says now', []];
    private bool $isIndexed = true;

    /** @var (\Closure(): void)|null what happens while the file is read */
    private ?\Closure $meanwhile = null;

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir().'/edited-'.bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir.'/notes.docx', 'bytes');
        $this->file = (new File())->setUserId(4)->setFileName('notes.docx')->setFileType('docx')->setFilePath('notes.docx')->setStatus('uploaded')->setFileText('')->setGroupKey('offers');
        (new \ReflectionProperty(File::class, 'id'))->setValue($this->file, 9);
        $this->locks = new WopiLockStore(new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        $this->marks = new EditedFileMarks($dir);
    }

    public function testASearchableFileIsSearchableAgain(): void
    {
        $this->saved(isSearchable: true);
        // A chat read the text while the document was open.
        $this->file->setFileText('What an older version said')->setStatus('processed');
        $this->read();

        $this->assertSame(['read', 'drop entries', 'index: What it says now in offers'], $this->done);
        $this->assertSame('What it says now', $this->file->getFileText());
        $this->assertNull($this->marks->of('notes.docx'));
    }

    public function testAnAttachmentGetsItsTextBackAndNoEntries(): void
    {
        $this->saved(isSearchable: false);
        $this->read();

        $this->assertSame(['read as attachment'], $this->done);
        $this->assertNull($this->marks->of('notes.docx'));
    }

    public function testAFileThatWasNotSavedIsNotRead(): void
    {
        $this->read();

        $this->assertSame([], $this->done);
    }

    public function testAFileThatIsOpenAgainIsReadLater(): void
    {
        $this->saved(isSearchable: true);
        $this->locks->lock(9, 'held');
        $this->read();

        $this->assertSame(['ask in '.self::ABANDONED], $this->done);
        $this->assertNotNull($this->marks->of('notes.docx'));
    }

    public function testAFileSomebodyReadsAtThisMomentWaitsForThat(): void
    {
        $this->saved(isSearchable: false);
        $this->file->setStatus('extracting');
        $this->read();
        $this->assertSame(['ask in 30'], $this->done);

        $this->done = [];
        $this->file->setUpdatedAt(time() - 1000);
        $this->read();
        $this->assertSame(['read as attachment'], $this->done, 'That process died.');
    }

    /** What was read is about the version before, and its text and entries must not pass for the new one. */
    public function testASaveWhileItIsReadLeavesTheFileUnread(): void
    {
        $this->saved(isSearchable: true);
        $this->meanwhile = fn () => $this->saved(isSearchable: true);
        $this->read();

        $this->assertSame(['read', 'drop entries', 'index: What it says now in offers', 'ask in '.self::ABANDONED], $this->done);
        $this->assertSame(['', 'uploaded', File::VECTOR_STATE_STALE], [$this->file->getFileText(), $this->file->getStatus(), $this->file->getVectorState()]);
        $this->assertNotNull($this->marks->of('notes.docx'));
    }

    /** Until the new text is there, the search finds the one before. */
    public function testAReaderThatIsDownCostsNoEntriesAndIsAskedAgain(): void
    {
        $this->saved(isSearchable: true);
        foreach ([['', ['error' => 'no connection']], new \RuntimeException('broken')] as $failure) {
            $this->content = $failure;
            $this->done = [];
            $this->assertFailedReading();
            $this->assertSame(['read'], $this->done);
        }

        $this->content = ['What it says now', []];
        $this->read();
        $this->assertNull($this->marks->of('notes.docx'));
    }

    public function testAnIndexThatIsDownIsAskedAgain(): void
    {
        $this->saved(isSearchable: true);
        $this->isIndexed = false;
        $this->assertFailedReading();

        $this->assertSame(true, $this->marks->of('notes.docx')?->isSearchable);
    }

    public function testAnAttachmentNobodyCouldReadIsAskedAgain(): void
    {
        $this->saved(isSearchable: false);
        $this->content = ['', ['error' => 'no connection']];
        $this->assertFailedReading();
    }

    public function testADocumentSomebodyEmptiedIsNotFoundAnyMore(): void
    {
        $this->saved(isSearchable: true);
        $this->content = ['', []];
        $this->read();

        $this->assertSame(['read', 'drop entries'], $this->done);
        $this->assertSame([File::VECTOR_STATE_NONE, 0], [$this->file->getVectorState(), $this->file->getChunkCount()]);
        $this->assertNull($this->marks->of('notes.docx'));
    }

    public function testACopyStaysOutdatedWhenItsSourceHasSomethingNewer(): void
    {
        $this->saved(isSearchable: true);
        $this->file->setStale(true);
        $this->meanwhile = function (): void {
            $this->file->setStale(false);
        };
        $this->read();

        $this->assertTrue($this->file->isStale());
    }

    private function saved(bool $isSearchable): void
    {
        $this->file->setVectorState($isSearchable ? File::VECTOR_STATE_STALE : File::VECTOR_STATE_NONE)->setChunkCount($isSearchable ? 3 : 0);
        $this->assertTrue($this->marks->set('notes.docx', new EditedFileMark(bin2hex(random_bytes(4)), $isSearchable, true)));
    }

    private function assertFailedReading(): void
    {
        try {
            $this->read();
            $this->fail('The queue has to hear that nobody could read the file.');
        } catch (\RuntimeException) {
            $this->assertNotNull($this->marks->of('notes.docx'));
        }
    }

    private function read(): void
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($this->file);
        $texts = $this->createStub(InputFileText::class);
        $texts->method('read')->willReturnCallback(function (): ?string {
            $this->done[] = 'read as attachment';

            return \is_array($this->content) && '' !== $this->content[0] ? $this->content[0] : null;
        });
        $processor = $this->createStub(FileProcessor::class);
        $processor->method('extractText')->willReturnCallback(function (): array {
            $this->done[] = 'read';

            return \is_array($this->content) ? $this->content : throw $this->content;
        });
        $entries = $this->createStub(VectorStorageFacade::class);
        $entries->method('deleteByFile')->willReturnCallback(function (): int {
            $this->done[] = 'drop entries';

            return 3;
        });
        $indexer = $this->createStub(FileIndexer::class);
        $indexer->method('index')->willReturnCallback(function (File $file, IndexRequest $request): IndexOutcome {
            $this->done[] = 'index: '.$request->text.' in '.$request->groupKey;
            ($this->meanwhile ?? static fn () => null)();

            return $this->isIndexed ? IndexOutcome::done(3, $request->groupKey, 'qdrant') : IndexOutcome::failed($request->groupKey);
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps): Envelope {
            $delay = $stamps[0] ?? null;
            $this->done[] = 'ask in '.($delay instanceof DelayStamp ? intdiv($delay->getDelay(), 1000) : 0);

            return new Envelope($message);
        });
        $queue = new EditedFileQueue($bus, new NullLogger());
        $updates = new WopiFileUpdate(
            $this->createStub(EntityManagerInterface::class),
            new DocumentThumbnailDispatcher($this->createStub(MessageBusInterface::class), new OfficeConverterClient(new MockHttpClient(), new NullLogger(), '', 1000)),
            $this->createStub(StorageQuotaService::class),
            $this->marks,
            $queue,
            new NullLogger(),
            sys_get_temp_dir(),
        );

        (new ReadEditedFileMessageHandler(new EditedFileReader($files, $this->locks, $updates, $this->marks, $queue, $texts, $processor, $entries, $indexer)))(new ReadEditedFileMessage(9));
    }
}
