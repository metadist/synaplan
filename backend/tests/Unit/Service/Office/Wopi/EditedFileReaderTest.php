<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Wopi;

use App\Entity\File;
use App\Message\ReadEditedFileMessage;
use App\MessageHandler\ReadEditedFileMessageHandler;
use App\Model\EditedFileMark;
use App\Repository\FileRepository;
use App\Service\File\FileFailure;
use App\Service\File\FileHelper;
use App\Service\File\FileProcessor;
use App\Service\File\Index\FileIndexer;
use App\Service\File\Index\IndexOutcome;
use App\Service\File\Index\IndexRequest;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\File\Office\EditedFileMarks;
use App\Service\File\Office\OfficeConverterClient;
use App\Service\Office\Wopi\EditedFileQueue;
use App\Service\Office\Wopi\EditedFileReader;
use App\Service\Office\Wopi\StoredDocumentWrite;
use App\Service\Office\Wopi\WopiFileUpdate;
use App\Service\Office\Wopi\WopiLockStore;
use App\Service\Usage\StorageQuotaService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class EditedFileReaderTest extends TestCase
{
    private const ABANDONED = 1860;

    private File $file;
    private string $dir;
    private WopiLockStore $locks;
    private EditedFileMarks $marks;

    /** @var list<string> what happened to the file, in this order */
    private array $done = [];

    /** @var array{string, array<string, mixed>}|\Throwable what the readers say */
    private array|\Throwable $content = ['What it says now', []];
    private bool $isIndexed = true;
    private bool $isIndexBusy = false;
    private ?\Closure $beforeClear = null;
    /** What somebody else has written into the row before it is locked. */
    private ?\Closure $onRefresh = null;
    private bool $isPending = false;
    private bool $isQueueDown = false;

    /** @var (\Closure(): void)|null what happens while the file is read */
    private ?\Closure $whileRead = null;

    /** @var (\Closure(): void)|null what happens while the file is indexed */
    private ?\Closure $whileIndexed = null;

    protected function setUp(): void
    {
        $this->dir = $dir = sys_get_temp_dir().'/edited-'.bin2hex(random_bytes(6));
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

        $this->assertSame(['read', 'index: What it says now in offers'], $this->done);
        $this->assertSame('What it says now', $this->file->getFileText());
        $this->assertNull($this->marks->of('notes.docx'));
    }

    public function testAnAttachmentGetsItsTextBackAndNoEntries(): void
    {
        $this->saved(isSearchable: false);
        $this->read();

        $this->assertSame(['read'], $this->done);
        $this->assertSame(['What it says now', 'extracted', File::VECTOR_STATE_NONE], [$this->file->getFileText(), $this->file->getStatus(), $this->file->getVectorState()]);
        $this->assertNull($this->marks->of('notes.docx'));
    }

    /** "Make searchable" works while the document is open, and the last save knew nothing of it. */
    public function testAFileMadeSearchableAfterItsLastSaveStaysSearchable(): void
    {
        $this->saved(isSearchable: false);
        $this->file->setVectorState(File::VECTOR_STATE_VECTORIZED)->setChunkCount(2);
        $this->isIndexed = false;
        $this->assertFailedReading();
        $this->assertTrue($this->marks->of('notes.docx')?->isSearchable, 'The next try knows it, too.');

        $this->isIndexed = true;
        $this->done = [];
        $this->read();
        $this->assertSame(['read', 'index: What it says now in offers'], $this->done);
    }

    public function testAFileMadeSearchableWhileItIsReadIsIndexedWithWhatWasRead(): void
    {
        $this->saved(isSearchable: false);
        $this->whileRead = function (): void {
            $this->file->setVectorState(File::VECTOR_STATE_VECTORIZED)->setChunkCount(2);
        };
        $this->read();

        $this->assertSame(['read', 'index: What it says now in offers'], $this->done);
        $this->assertNull($this->marks->of('notes.docx'));
    }

    /** A chat changed the file, or somebody restored a version, in the seconds it took to read it. */
    public function testAFileWrittenByAnotherWhileItIsReadKeepsTheTextOfThatOne(): void
    {
        $this->saved(isSearchable: true);
        $this->whileRead = function (): void {
            $this->write()->run($this->file, $this->dir.'/notes.docx', static fn (): bool => true, function (): File {
                $this->done[] = 'written';

                return $this->file->setFileText('What the chat wrote');
            });
        };
        $this->read();

        $this->assertSame(['read', 'written', 'ask in 0', 'ask in '.self::ABANDONED], $this->done);
        $this->assertSame('What the chat wrote', $this->file->getFileText());
        $this->assertTrue($this->marks->of('notes.docx')?->isSearchable);
    }

    /** As after a save in the editor. Else the search finds what it said before, or a run that works on that text ends as failed. */
    #[TestWith(['vectorized', File::VECTOR_STATE_VECTORIZED, 3, File::VECTOR_STATE_STALE])]
    #[TestWith(['vectorizing', File::VECTOR_STATE_PENDING, 0, File::VECTOR_STATE_NONE])]
    public function testASearchableFileThatAChatChangesIsReadForTheSearchAgain(string $status, string $state, int $chunks, string $then): void
    {
        $this->file->setFileText('What it said before')->setStatus($status)->setVectorState($state)->setChunkCount($chunks);

        $this->write()->run($this->file, $this->dir.'/notes.docx', static fn (): bool => true, fn (): File => $this->file->setFileText('What the chat wrote'));
        $this->assertSame(['ask in 0'], $this->done);
        $this->assertSame(['What the chat wrote', 'uploaded', $then], [$this->file->getFileText(), $this->file->getStatus(), $this->file->getVectorState()]);

        $this->done = [];
        $this->read();
        $this->assertSame(['read', 'index: What it says now in offers'], $this->done);
    }

    public function testAFileThatWaitsForNoReaderIsJustWritten(): void
    {
        $written = $this->write()->run($this->file, $this->dir.'/notes.docx', static fn (): bool => true, $this->written(...));

        $this->assertSame($this->file, $written);
        $this->assertSame(['written'], $this->done);
        $this->assertNull($this->marks->of('notes.docx'));
    }

    public function testAFileThatIsAnotherOneByNowIsNotWritten(): void
    {
        $this->saved(isSearchable: true);
        $before = $this->marks->of('notes.docx');

        $this->assertNull($this->write()->run($this->file, $this->dir.'/notes.docx', static fn (): bool => false, $this->written(...)));
        $this->assertSame([], $this->done);
        $this->assertEquals($before, $this->marks->of('notes.docx'), 'Whoever reads the file goes on.');
    }

    /** Else the one that reads the version before takes its text for that of the new one. */
    public function testAFileIsNotWrittenWithoutItsMark(): void
    {
        $this->fileWhoseMarkStaysAsItIs(isSearchable: true);

        try {
            $this->write()->run($this->file, $this->dir.'/notes.docx', static fn (): bool => true, $this->written(...));
            $this->fail('The storage did not take the mark.');
        } catch (\RuntimeException) {
            $this->assertSame([], $this->done);
        }
    }

    public function testAFileThatIsSearchableNowIsNotReadWhenNobodyCanSaySo(): void
    {
        $this->fileWhoseMarkStaysAsItIs(isSearchable: false);
        $this->file->setVectorState(File::VECTOR_STATE_VECTORIZED)->setChunkCount(2);

        $this->expectException(\RuntimeException::class);
        $this->read();
    }

    public function testAMarkThatCannotBeWrittenLeavesTheOneBefore(): void
    {
        $this->saved(isSearchable: true);
        $before = $this->marks->of('notes.docx');

        $this->assertFalse($this->marks->set('gone/notes.docx', new EditedFileMark('b', false, false)));
        $this->assertEquals($before, $this->marks->of('notes.docx'));
        $this->assertTrue($this->marks->set('notes.docx', new EditedFileMark('b', false, false)));
        $this->assertSame('b', $this->marks->of('notes.docx')?->revision);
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
        $this->assertSame(['read'], $this->done, 'That process died.');
    }

    /** The one that is slower would write its older text over the newer one. */
    public function testOnlyOneReadsAFileAtATime(): void
    {
        $this->saved(isSearchable: true);
        $this->whileRead = function (): void {
            $this->whileRead = null;
            $this->read();
        };
        $this->read();

        $this->assertSame(['read', 'ask in 30', 'index: What it says now in offers'], $this->done);
    }

    public function testASaveWhileItIsReadChangesNothing(): void
    {
        $this->saved(isSearchable: true);
        $this->whileRead = fn () => $this->saved(isSearchable: true);
        $this->read();

        $this->assertSame(['read', 'ask in '.self::ABANDONED], $this->done, 'The search keeps what it has.');
        $this->assertSame(['', 3], [$this->file->getFileText(), $this->file->getChunkCount()]);
        $this->assertNotNull($this->marks->of('notes.docx'));
    }

    /** Whatever replaces or deletes the file takes the mark along. */
    public function testAFileThatWasReplacedMeanwhileKeepsWhatItGot(): void
    {
        $this->saved(isSearchable: true);
        $this->whileRead = function (): void {
            $this->marks->clear('notes.docx');
            $this->file->setFileText('From somewhere else');
        };
        $this->read();

        $this->assertSame(['read'], $this->done);
        $this->assertSame('From somewhere else', $this->file->getFileText());
    }

    /** What was indexed is about the version before, and its text and entries must not pass for the new one. */
    public function testASaveWhileItIsIndexedLeavesTheFileUnread(): void
    {
        $this->saved(isSearchable: true);
        $this->whileIndexed = fn () => $this->saved(isSearchable: true);
        $this->read();

        $this->assertSame(['read', 'index: What it says now in offers', 'ask in '.self::ABANDONED], $this->done);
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

    /** Somebody puts the text before into the index, and would go on after it was deleted. */
    public function testAnEmptiedDocumentWaitsForWhoeverIsAtItsIndex(): void
    {
        $this->saved(isSearchable: true);
        $this->content = ['', []];
        $this->isIndexBusy = true;
        $this->assertFailedReading();
        $this->assertSame(['read', 'clear the index'], $this->done);

        $this->isIndexBusy = false;
        $this->read();
        $this->assertNull($this->marks->of('notes.docx'));
    }

    /** The entries can be of that version: somebody made it searchable right away. */
    public function testAnEmptiedDocumentThatIsSavedAgainKeepsWhatTheIndexHas(): void
    {
        $this->saved(isSearchable: true);
        $this->content = ['', []];
        $this->beforeClear = fn () => $this->saved(isSearchable: true);
        $this->assertFailedReading();

        $this->assertSame(['read'], $this->done);
    }

    /** It takes only the lock of the row, and comes between two looks at it. */
    public function testAFileThatAnUploadReplacesKeepsNothingOfTheVersionBefore(): void
    {
        $this->saved(isSearchable: true);
        $this->whileRead = function (): void {
            $this->onRefresh = fn () => $this->file->setFilePath('notes-2.docx')->setFileText('The upload')->setStatus('vectorized');
        };
        $this->read();

        $this->assertSame(['read'], $this->done);
        $this->assertSame(['The upload', 'vectorized'], [$this->file->getFileText(), $this->file->getStatus()]);
    }

    public function testAnIndexThatIsDownIsAskedAgain(): void
    {
        $this->saved(isSearchable: true);
        $this->isIndexed = false;
        $this->assertFailedReading();

        $this->assertSame(true, $this->marks->of('notes.docx')?->isSearchable);
    }

    /** Nobody else would ask for this file again, so the message must not count as done. */
    public function testAQueueThatIsDownDoesNotEndTheAsking(): void
    {
        $this->saved(isSearchable: true);
        $this->locks->lock(9, 'held');
        $this->isQueueDown = true;
        $this->assertFailedReading();

        $this->locks->unlock(9, 'held');
        $this->file->setStatus('extracting');
        $this->assertFailedReading();
    }

    public function testALargeFileIsDoneWhenItsOwnRunGoesOn(): void
    {
        $this->saved(isSearchable: true);
        $this->isPending = true;
        $this->read();

        $this->assertNull($this->marks->of('notes.docx'));
    }

    /** With a password on it, for instance. What it said before is not for the search any more. */
    public function testADocumentNobodyCanOpenSaysSo(): void
    {
        $this->saved(isSearchable: true);
        $this->content = ['', ['error' => 'encrypted', 'refused' => true]];
        $this->read();

        $this->assertSame(['read', 'clear the index'], $this->done);
        $this->assertSame([File::VECTOR_STATE_FAILED, FileFailure::NO_TEXT, 0], [$this->file->getVectorState(), $this->file->getFailure(), $this->file->getChunkCount()]);
        $this->assertNull($this->marks->of('notes.docx'));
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

        $this->assertSame(['read', 'clear the index'], $this->done);
        $this->assertSame([File::VECTOR_STATE_FAILED, FileFailure::EMPTY_DOCUMENT, 0], [$this->file->getVectorState(), $this->file->getFailure(), $this->file->getChunkCount()], 'It was read, and nothing is written in it: that is no failed reading.');
        $this->assertNull($this->marks->of('notes.docx'));
        $this->assertTrue(WopiFileUpdate::isSearchable($this->file), 'With the next version that has a text it is found again.');
    }

    /**
     * A new document is empty ({@see \App\Service\Office\NewOfficeDocument}).
     * Saved from the editor with a format or a second sheet and no word, it
     * still is. The save after that, with a text, puts it into the search.
     */
    public function testANewDocumentSavedWithoutATextIsStillEmptyAndFoundOnceItHasOne(): void
    {
        $this->file->setStatus('extracted')->setChunkCount(0)->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::EMPTY_DOCUMENT);

        $this->savedFromTheEditor();
        $this->content = ['', []];
        $this->read();

        $this->assertSame([File::VECTOR_STATE_FAILED, FileFailure::EMPTY_DOCUMENT, 0], [$this->file->getVectorState(), $this->file->getFailure(), $this->file->getChunkCount()]);

        $this->savedFromTheEditor();
        $this->content = ['Rent 1200', []];
        $this->read();

        $this->assertSame(['read', 'clear the index', 'read', 'index: Rent 1200 in offers'], $this->done);
        $this->assertSame(['Rent 1200', null], [$this->file->getFileText(), $this->file->getFailure()]);
    }

    /** A password on a document that was empty before: now it is one nobody can read. */
    public function testAnEmptyDocumentNobodyCanOpenAnyMoreIsAFailedReading(): void
    {
        $this->file->setStatus('extracted')->setChunkCount(0)->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::EMPTY_DOCUMENT);

        $this->savedFromTheEditor();
        $this->content = ['', ['error' => 'encrypted', 'refused' => true]];
        $this->read();

        $this->assertSame([File::VECTOR_STATE_FAILED, FileFailure::NO_TEXT], [$this->file->getVectorState(), $this->file->getFailure()]);
    }

    public function testAnEmptyDocumentNobodySearchesIsNoFailure(): void
    {
        $this->saved(isSearchable: false);
        $this->content = ['', []];
        $this->read();

        $this->assertSame([File::VECTOR_STATE_NONE, false], [$this->file->getVectorState(), WopiFileUpdate::isSearchable($this->file)]);
    }

    /** The stored name of an upload can be as long as the storage allows. */
    public function testAFileWithALongNameIsMarkedAndWritten(): void
    {
        foreach ([200, 237, 241, 255] as $length) {
            $name = str_repeat('a', $length - 5).'.docx';
            $this->assertTrue($this->marks->set($name, new EditedFileMark('b', true, false)), (string) $length);
            $this->assertSame('b', $this->marks->of($name)?->revision);
            $this->assertTrue(FileHelper::replaceFile($this->dir.'/'.$name, 'new bytes'));
            $this->assertSame('new bytes', file_get_contents($this->dir.'/'.$name));
            $this->marks->clear($name);
            $this->assertNull($this->marks->of($name));
        }
        $this->assertSame([], glob($this->dir.'/.{new,old}-*', \GLOB_BRACE));
    }

    private function saved(bool $isSearchable): void
    {
        $this->file->setVectorState($isSearchable ? File::VECTOR_STATE_STALE : File::VECTOR_STATE_NONE)->setChunkCount($isSearchable ? 3 : 0);
        $this->assertTrue($this->marks->set('notes.docx', new EditedFileMark(bin2hex(random_bytes(4)), $isSearchable, true)));
    }

    /** What a save from the editor does to the row, before anybody has read the new bytes. */
    private function savedFromTheEditor(): void
    {
        $isSearchable = WopiFileUpdate::isSearchable($this->file);
        WopiFileUpdate::outdate($this->file);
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
        $processor = $this->createStub(FileProcessor::class);
        $processor->method('extractText')->willReturnCallback(function (): array {
            $this->done[] = 'read';
            ($this->whileRead ?? static fn () => null)();

            return \is_array($this->content) ? $this->content : throw $this->content;
        });
        $indexer = $this->createStub(FileIndexer::class);
        $indexer->method('clear')->willReturnCallback(function (File $file, callable $isCurrent): bool {
            ($this->beforeClear ?? static fn () => null)();
            if (!$isCurrent()) {
                return false;
            }
            $this->done[] = 'clear the index';

            return !$this->isIndexBusy;
        });
        $indexer->method('index')->willReturnCallback(function (File $file, IndexRequest $request): IndexOutcome {
            $this->done[] = 'index: '.$request->text.' in '.$request->groupKey;
            ($this->whileIndexed ?? static fn () => null)();

            return match (true) {
                !$this->isIndexed => IndexOutcome::failed($request->groupKey),
                $this->isPending => IndexOutcome::pending(3, $request->groupKey, 'qdrant'),
                default => IndexOutcome::done(3, $request->groupKey, 'qdrant'),
            };
        });
        $queue = new EditedFileQueue($this->bus(), new NullLogger());
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('refresh')->willReturnCallback(fn () => null === $this->onRefresh ? null : ($this->onRefresh)());
        $updates = new WopiFileUpdate(
            $em,
            new DocumentThumbnailDispatcher($this->createStub(MessageBusInterface::class), new OfficeConverterClient(new MockHttpClient(), new NullLogger(), '', 1000)),
            $this->createStub(StorageQuotaService::class),
            $this->marks,
            $queue,
            new NullLogger(),
            sys_get_temp_dir(),
        );

        (new ReadEditedFileMessageHandler(new EditedFileReader($files, $this->locks, $updates, $this->marks, $queue, $processor, $indexer, $em)))(new ReadEditedFileMessage(9));
    }

    /** The path of the mark is as long as the system allows, and the name a new one has first is longer. */
    private function fileWhoseMarkStaysAsItIs(bool $isSearchable): void
    {
        $rest = 4094 - \strlen($this->dir.'/'.EditedFileMarks::relativePath('n.docx'));
        $folders = str_repeat(str_repeat('a', 199).'/', intdiv($rest, 200) - 1);
        $folders .= str_repeat('b', intdiv($rest - \strlen($folders), 2) - 1).'/';
        $folders .= str_repeat('c', $rest - \strlen($folders) - 1).'/';
        mkdir($this->dir.'/'.$folders, recursive: true);
        $this->file->setFilePath($folders.'n.docx');
        file_put_contents($this->dir.'/'.EditedFileMarks::relativePath($this->file->getFilePath()), (new EditedFileMark('before', $isSearchable, true))->toJson());
        $this->assertNotNull($this->marks->of($this->file->getFilePath()));
    }

    private function write(): StoredDocumentWrite
    {
        return new StoredDocumentWrite($this->locks, $this->marks, new EditedFileQueue($this->bus(), new NullLogger()), $this->createStub(EntityManagerInterface::class), new NullLogger());
    }

    private function written(): File
    {
        $this->done[] = 'written';

        return $this->file;
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps): Envelope {
            if ($this->isQueueDown) {
                throw new TransportException('no connection');
            }
            $delay = $stamps[0] ?? null;
            $this->done[] = 'ask in '.($delay instanceof DelayStamp ? intdiv($delay->getDelay(), 1000) : 0);

            return new Envelope($message);
        });

        return $bus;
    }
}
