<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File\Index;

use App\AI\Service\AiFacade;
use App\Entity\File;
use App\Entity\Model;
use App\Message\IndexFileChunks;
use App\Model\EditedFileMark;
use App\Model\FileIndexingRow;
use App\Repository\FileIndexingQuery;
use App\Repository\FileRepository;
use App\Repository\UserRepository;
use App\Service\File\FileFailure;
use App\Service\File\FileHelper;
use App\Service\File\FileStorageService;
use App\Service\File\Index\FileIndexed;
use App\Service\File\Index\FileIndexer;
use App\Service\File\Index\IndexCompletion;
use App\Service\File\Index\IndexOutcome;
use App\Service\File\Index\IndexRequest;
use App\Service\File\Index\IndexSpool;
use App\Service\File\Index\IndexStep;
use App\Service\File\Office\EditedFileMarks;
use App\Service\File\TextChunker;
use App\Service\File\VectorizationService;
use App\Service\ModelConfigService;
use App\Service\RAG\VectorStorage\DTO\VectorChunk;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A file too large for its request: what the request leaves, how a worker goes
 * on, and that every way it can break ends in a state that says so.
 */
final class BackgroundIndexingTest extends TestCase
{
    private const FILE = 46;
    private const USER = 7;

    private string $dir;
    private ?File $file;
    private string $folder = 'plans';
    private string $path = 'a.txt';
    private LockFactory $locks;

    /** @var array<int, VectorChunk> by position, as the vector store keeps them */
    private array $index = [];
    /** @var list<IndexFileChunks> */
    private array $queue = [];
    /** @var list<FileIndexed> */
    private array $indexed = [];
    /** Run in place of storing a window: an outage, or what somebody else does meanwhile. */
    private ?\Closure $onStore = null;
    /** What somebody else did to the row before the end of a cloud file is written. */
    private ?\Closure $onRefresh = null;
    private bool $modelAnswers = true;
    /** Whether the row still has the text that is to be indexed. */
    private bool $hasText = true;
    /** What the row says since somebody else has read the file. */
    private ?string $newText = null;
    private int $batches = 0;
    /** @var list<string> texts the model never takes, although it answers */
    private array $refusedTexts = [];
    /** Entries without a fixed ID, as MariaDB keeps them. */
    private bool $rowsAreAppended = false;
    private bool $storeTakes = true;
    private bool $isDeleted = true;
    private string $store = 'qdrant';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/index-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir.'/a.txt', 'the stored file');
        $this->file = (new File())->setUserId(self::USER)->setFilePath('a.txt')->setFileName('a.txt')->setGroupKey('plans')->setStatus('extracted');
        (new \ReflectionProperty(File::class, 'id'))->setValue($this->file, self::FILE);
        $this->locks = new LockFactory(new InMemoryStore());
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        set_time_limit(0);
    }

    public function testAFileThatFitsIntoTheRequestIsDoneWhenItAnswers(): void
    {
        $outcome = $this->start(microtime(true) + 60);

        self::assertTrue($outcome->success);
        self::assertFalse($outcome->pending);
        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame([], $this->queue);
        self::assertSame(['a.txt'], $this->storedNames());
    }

    public function testTheRestOfALargeFileIsIndexedByAWorkerToTheSameEntries(): void
    {
        $this->start(microtime(true) + 60);
        $atOnce = $this->entries();
        $this->index = [];

        $outcome = $this->start(0.0);

        self::assertTrue($outcome->pending);
        self::assertSame('vectorizing', $this->file()->getStatus());
        self::assertSame(File::VECTOR_STATE_PENDING, $this->file()->getVectorState());
        self::assertCount(8, $this->index, 'the request indexes at least one window itself');
        self::assertCount(1, $this->queue);

        $this->work();

        self::assertSame($atOnce, $this->entries());
        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame(\count($atOnce), $this->file()->getChunkCount());
        self::assertSame(['a.txt'], $this->storedNames(), 'nothing of the text stays behind');
        self::assertEquals([new FileIndexed(self::FILE, self::USER, 'plans')], $this->indexed);
    }

    public function testAWorkerThatDiesIsFollowedByOneThatGoesOnWhereItStopped(): void
    {
        $this->start(0.0);
        $message = $this->queue[0];
        $calls = 0;
        $this->onStore = static function () use (&$calls): void {
            if (3 === ++$calls) {
                throw new \RuntimeException('killed');
            }
        };
        $this->step($message);
        $this->onStore = null;
        self::assertCount(8 * 3, $this->index);

        $stored = [];
        $this->onStore = static function (array $chunks) use (&$stored): void {
            $stored = [...$stored, ...array_map(static fn (VectorChunk $chunk): int => $chunk->chunkIndex, $chunks)];
        };
        $this->step($message);

        self::assertSame(24, min($stored), 'no window is stored twice');
        self::assertSame('vectorized', $this->file()->getStatus());
    }

    public function testAWindowStoredByAWorkerThatDiedBeforeItSavedItsPlaceIsNotThereTwice(): void
    {
        $this->rowsAreAppended = true;
        $this->start(microtime(true) + 60);
        $atOnce = $this->entries();
        $this->index = [];
        $this->start(0.0);
        $state = $this->dir.'/a.txt.index.json';
        $before = (string) file_get_contents($state);
        $message = $this->queue[0];
        $windows = 0;
        $this->onStore = static function () use (&$windows): void {
            if (2 === ++$windows) {
                throw new \RuntimeException('killed');
            }
        };
        $this->step($message);
        self::assertCount(16, $this->index);
        // As if the worker had been killed right after it stored the window.
        file_put_contents($state, $before);
        $this->onStore = null;

        $this->step($message);

        self::assertSame($atOnce, $this->entries());
        self::assertSame('vectorized', $this->file()->getStatus());
    }

    public function testAStateThatCannotBeWrittenIsNotTakenForADeletedFile(): void
    {
        $this->start(0.0);
        $state = $this->dir.'/a.txt.index.json';
        $good = (string) file_get_contents($state);
        $this->onStore = function () use ($state): void {
            $this->onStore = null;
            file_put_contents($state, 'half of a st');
        };
        $this->step(array_shift($this->queue));
        self::assertNotSame([], $this->index, 'what is in the index stays');
        self::assertCount(1, $this->queue, 'the step is tried again');
        file_put_contents($state, $good);

        $this->work();

        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame(range(0, $this->file()->getChunkCount() - 1), array_keys($this->entries()));
    }

    /** Who uploads a file can have it deleted once it is searchable. */
    public function testASourceNobodyKeepsGoesUnlessSomebodyChangedItMeanwhile(): void
    {
        $marks = new EditedFileMarks($this->dir);
        $request = new IndexRequest('text', self::USER, 'plans', 0, retainSource: false);
        $this->onRefresh = static fn () => $marks->set('a.txt', new EditedFileMark('r', true, false));
        self::assertTrue($this->completion()->succeed($this->file(), 3, $request, 'a.txt', null, null));
        self::assertFileExists($this->dir.'/a.txt');

        $marks->clear('a.txt');
        $stamp = $this->completion()->stampOf('a.txt');
        // Saved, read and indexed again after this one had published: there is no mark any more.
        $this->onRefresh = function (): void {
            $this->onRefresh = fn () => self::assertTrue(FileHelper::replaceFile($this->dir.'/a.txt', 'what was typed since'));
        };
        self::assertTrue($this->completion()->succeed($this->file(), 3, $request, 'a.txt', null, $stamp));
        self::assertStringEqualsFile($this->dir.'/a.txt', 'what was typed since');

        self::assertTrue($this->completion()->succeed($this->file(), 3, $request, 'a.txt', null, null));
        self::assertFileDoesNotExist($this->dir.'/a.txt');
    }

    public function testAPlaceTheModelNeverTakesIsLeftOutAndTheRestIsSearchable(): void
    {
        $this->start(microtime(true) + 60);
        $texts = array_column($this->entries(), 0);
        $all = \count($texts);
        $this->index = [];
        $this->start(0.0);
        $this->refusedTexts = \array_slice($texts, 16, 8);

        $this->work();

        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame([...range(0, 15), ...range(24, $all - 1)], array_keys($this->entries()));
        self::assertSame($all - 8, $this->file()->getChunkCount());
    }

    public function testAPauseOfTheModelDuringTheRequestLeavesNothingOut(): void
    {
        $this->start(microtime(true) + 60);
        $atOnce = $this->entries();
        $this->index = [];
        $this->refusedTexts = \array_slice(array_column($atOnce, 0), 16, 8);

        self::assertTrue($this->start(microtime(true) + 60)->pending);
        $this->refusedTexts = [];
        $this->work();

        self::assertSame($atOnce, $this->entries());
        self::assertSame('vectorized', $this->file()->getStatus());
    }

    public function testARequestStopsAskingAModelThatDoesNotAnswer(): void
    {
        $this->modelAnswers = false;

        self::assertFalse($this->start(microtime(true) + 60)->success);

        self::assertFailed($this->file(), FileFailure::NOT_SAVED);
        self::assertSame(2, $this->batches, 'not once for every part of a large file');
    }

    public function testABeginningTheModelNeverTakesIsLeftOut(): void
    {
        $this->start(microtime(true) + 60);
        $texts = array_column($this->entries(), 0);
        $this->index = [];
        $this->refusedTexts = \array_slice($texts, 0, 8);

        $this->start(microtime(true) + 60);
        $this->work();

        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame(range(8, \count($texts) - 1), array_keys($this->entries()));
    }

    public function testAnEndTheModelNeverTakesIsLeftOutToo(): void
    {
        $this->start(microtime(true) + 60);
        $texts = array_column($this->entries(), 0);
        $all = \count($texts);
        $this->index = [];
        $this->start(0.0);
        $this->refusedTexts = \array_slice($texts, -($all % 8));

        $this->work();

        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame(range(0, $all - 1 - $all % 8), array_keys($this->entries()));
        self::assertGreaterThan(0, $all % 8);
    }

    public function testTextSavedWhileAWindowIsOnItsWayLeavesNothingOfTheOldOne(): void
    {
        $this->start(0.0);
        // The office editor stores the new document and drops the entries, but not this window.
        $this->onStore = function (): void {
            $this->index = [];
            $this->file()->setStatus('uploaded');
        };

        $this->work();

        self::assertSame([], $this->index);
        self::assertSame(['a.txt'], $this->storedNames());
        self::assertSame('uploaded', $this->file()->getStatus());
    }

    public function testARunThatDiedAfterItWasDoneKeepsItsEntries(): void
    {
        $this->start(0.0);
        $this->file()->setStatus('vectorized');

        $this->work();

        self::assertCount(8, $this->index);
        self::assertSame(['a.txt'], $this->storedNames());
    }

    public function testAMessageThatArrivesTwiceDoesNothingTheSecondTime(): void
    {
        $this->start(0.0);
        $message = $this->queue[0];
        $this->step($message);
        $before = $this->entries();
        $this->onStore = static fn () => self::fail('a finished run is not worked on again');

        $this->step($message);

        self::assertSame($before, $this->entries());
        self::assertCount(1, $this->indexed);
    }

    public function testAnOutageOfTheModelIsWaitedForAndThenEndsAsFailed(): void
    {
        $this->start(0.0);
        $this->modelAnswers = false;

        $runs = $this->work();

        self::assertGreaterThan(2, $runs, 'it is tried more than once');
        self::assertFailed($this->file(), FileFailure::NOT_SAVED);
        self::assertSame([], $this->index, 'half a file is not searchable');
        self::assertSame(['a.txt'], $this->storedNames());
    }

    public function testAnOutageThatEndsLeavesNothingOut(): void
    {
        $this->start(0.0);
        $this->modelAnswers = false;
        $this->step(array_shift($this->queue));
        $this->modelAnswers = true;

        $this->work();

        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame(range(0, \count($this->index) - 1), array_keys($this->index));
    }

    public function testAnOutageOfTheVectorStoreLeavesNothingOut(): void
    {
        $this->start(0.0);
        $this->storeTakes = false;
        $this->step(array_shift($this->queue));
        self::assertCount(8, $this->index);
        self::assertSame('vectorizing', $this->file()->getStatus());
        $this->storeTakes = true;

        $this->work();

        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame(range(0, $this->file()->getChunkCount() - 1), array_keys($this->entries()));
    }

    public function testAFileStaysInOneStoreWhenSearchTurnsToAnother(): void
    {
        $this->start(0.0);
        $this->store = 'mariadb';
        for ($i = 0; $i < 20 && [] !== $this->queue; ++$i) {
            $this->step(array_shift($this->queue));
        }
        self::assertCount(8, $this->index, 'nothing goes into the other store');
        self::assertSame([], $this->queue, 'then the reaper goes on looking');
        self::assertSame('vectorizing', $this->file()->getStatus());

        $this->store = 'qdrant';
        self::assertTrue($this->indexer()->revive($this->file()));
        $this->work();

        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame(range(0, $this->file()->getChunkCount() - 1), array_keys($this->entries()));
    }

    public function testAStoreThatGoesAwayDuringTheRequestIsWaitedFor(): void
    {
        $windows = 0;
        $this->onStore = function () use (&$windows): void {
            if (3 === ++$windows) {
                $this->storeTakes = false;
                $this->store = 'mariadb';
            }
        };
        self::assertTrue($this->start(microtime(true) + 60)->pending);
        $this->onStore = null;
        $this->storeTakes = true;
        $this->store = 'qdrant';

        $this->work();

        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame(range(0, $this->file()->getChunkCount() - 1), array_keys($this->entries()));
    }

    public function testARequestWithoutAVectorStoreEndsAsFailed(): void
    {
        $this->storeTakes = false;

        self::assertFalse($this->start(microtime(true) + 60)->success);
        self::assertFailed($this->file(), FileFailure::NOT_SAVED);
    }

    public function testAFileThatIsDeletedMeanwhileLeavesNothingInTheIndex(): void
    {
        $this->start(0.0);
        $this->onStore = function (): void {
            $this->file = null;
            unlink($this->dir.'/a.txt.index.json');
            unlink($this->dir.'/a.txt.index.jsonl');
        };

        $this->work();

        self::assertSame([], $this->index, 'also the window that was on its way when the file went');
        self::assertSame([], $this->queue);
        self::assertSame([], $this->indexed);
    }

    public function testTheEntriesGoAlsoWhenTheRowIsDeletedAfterTheStoredText(): void
    {
        $this->start(0.0);
        $this->onStore = function (): void {
            @unlink($this->dir.'/a.txt.index.json');
            @unlink($this->dir.'/a.txt.index.jsonl');
        };

        $this->work();

        self::assertSame([], $this->index);
    }

    public function testAMessageOfADeletedFileClearsWhatWasStoredLast(): void
    {
        $this->start(0.0);
        $this->file = null;

        $this->work();

        self::assertSame([], $this->index);
    }

    public function testAFileDeletedWhileItsRequestIndexesItLeavesNothing(): void
    {
        $file = $this->file();
        $this->onStore = function (): void {
            $this->file = null;
        };

        $outcome = $this->indexer()->index($file, new IndexRequest(str_repeat("Some text.\n", 90), self::USER, 'plans', 0, until: microtime(true) + 60));

        self::assertFalse($outcome->success);
        self::assertSame([], $this->index);
    }

    public function testAFileMovedMeanwhileIsIndexedInItsNewFolder(): void
    {
        $this->start(0.0);
        $this->onStore = function (): void {
            $this->folder = 'private';
        };

        $this->work();

        self::assertSame(['private'], array_values(array_unique(array_map(static fn (VectorChunk $chunk): string => $chunk->groupKey, $this->index))));
        self::assertSame('private', $this->indexed[0]->groupKey);
    }

    public function testAVersionReplacedDuringItsRequestIsLeftToTheNextOne(): void
    {
        $this->onStore = $this->newVersion(...);

        $outcome = $this->start(0.0, version: 'v1');

        self::assertFalse($outcome->success);
        self::assertSame('uploaded', $this->file()->getStatus());
        self::assertNotSame(File::VECTOR_STATE_FAILED, $this->file()->getVectorState(), 'the new version did not fail');
        self::assertSame([], $this->queue);
        self::assertSame(['a.txt'], $this->storedNames(), 'no text of the old version is put aside');
        self::assertSame([], $this->index, 'and none of it is found: the new version may hold no text at all');
    }

    /** A reader of the version before was still at it when the new one took its place. */
    #[TestWith([null])]
    #[TestWith(['v2'])]
    public function testWhatAReaderOfTheVersionBeforeStoredLastDoesNotStay(?string $cloudVersion): void
    {
        $this->index = [900 => new VectorChunk(self::USER, self::FILE, 'plans', 0, 900, 1, 1, 'What the file said before.', [0.1])];

        self::assertTrue($this->start(microtime(true) + 60, 'The new text.', $cloudVersion)->success);

        self::assertSame(['The new text.'], array_column($this->entries(), 0));
    }

    public function testAReaderStopsOnceANewVersionIsThere(): void
    {
        $windows = 0;
        $this->onStore = function () use (&$windows): void {
            ++$windows;
            $this->newVersion();
        };

        self::assertFalse($this->start(microtime(true) + 60, version: 'v1')->success);

        self::assertSame(1, $windows, 'It goes on with a text nobody will search for.');
        self::assertSame([], $this->index);
    }

    /** The text took minutes to read, and nothing was said about the file yet. */
    public function testAVersionReplacedBeforeItIsIndexedIsLeftAlone(): void
    {
        $this->file()->setSourceId('doc-1')->setStatus('uploaded');
        $this->path = 'b.txt';

        self::assertFalse($this->indexer()->index($this->file(), new IndexRequest('The old text.', self::USER, 'plans', 0))->success);
        self::assertSame('uploaded', $this->file()->getStatus());
        self::assertSame([[], []], [$this->index, $this->queue]);
    }

    public function testAVersionReplacedAtTheEndOfItsRunIsNotCalledSearchable(): void
    {
        $this->start(0.0, version: 'v1');
        $this->onRefresh = $this->newVersion(...);

        $this->work();

        self::assertSame('uploaded', $this->file()->getStatus());
        self::assertSame([], $this->index, 'the text of the old version is not found any more');
        self::assertSame([], $this->indexed);
    }

    public function testACloudFileMovedAtTheEndOfItsRunIsDoneInItsNewFolder(): void
    {
        $this->start(0.0, version: 'v1');
        $this->onRefresh = function (): void {
            $this->folder = 'private';
            $this->file()->setGroupKey('private');
        };

        $this->work();

        self::assertSame('vectorized', $this->file()->getStatus());
        self::assertSame(['private'], array_values(array_unique(array_map(static fn (VectorChunk $chunk): string => $chunk->groupKey, $this->index))));
        self::assertCount(1, $this->indexed);
    }

    /** Another upload took the place of the file; it is not read yet. */
    private function newVersion(): void
    {
        $this->path = 'b.txt';
        $this->file()->setFilePath('b.txt')->setSourceEtag('v2')->setStatus('uploaded');
        $this->file()->setVectorState(File::VECTOR_STATE_PENDING);
    }

    public function testNewTextReplacesARunThatStillWorksOnTheOldOne(): void
    {
        $this->start(0.0);
        $old = $this->queue[0];
        $this->start(microtime(true) + 60, 'Something else entirely, and short.');
        $this->onStore = static fn () => self::fail('the old text is not indexed any more');

        $this->step($old);

        self::assertCount(1, $this->index);
        self::assertSame('vectorized', $this->file()->getStatus());
    }

    public function testNewTextWaitsForTheWorkerThatStoresTheOldOne(): void
    {
        $this->start(0.0);
        $old = $this->queue[0];
        $this->queue = [];
        // While the worker of the old text stores a window, the person saves new text.
        $this->onStore = function (): void {
            $this->onStore = null;
            self::assertTrue($this->start(microtime(true) + 60, 'Something else entirely, and short.')->pending);
        };

        $this->step($old);
        self::assertSame([], $this->index, 'nothing of the old text stays');
        $this->work();

        self::assertSame(['Something else entirely, and short.'], array_column($this->entries(), 0));
        self::assertSame('vectorized', $this->file()->getStatus());
    }

    public function testASilentRunIsWokenAndGivenUpInTheEnd(): void
    {
        $this->start(0.0);
        $this->queue = [];

        self::assertTrue($this->indexer()->revive($this->file()));
        self::assertCount(1, $this->queue);

        for ($i = 0; $i < 20 && $this->indexer()->revive($this->file()); ++$i) {
        }
        self::assertLessThan(20, $i);
        self::assertFailed($this->file(), FileFailure::INTERRUPTED);
        self::assertSame([], $this->index);
    }

    public function testARequestThatDiedWithoutLeavingARunEndsAsFailed(): void
    {
        $this->file()->setStatus('vectorizing');

        self::assertFalse($this->indexer()->revive($this->file()));

        self::assertFailed($this->file(), FileFailure::INTERRUPTED);
    }

    public function testARequestWithoutALockStoreEndsAsFailed(): void
    {
        $store = $this->createStub(PersistingStoreInterface::class);
        $store->method('save')->willThrowException(new LockStorageException('Redis is away'));
        $this->locks = new LockFactory($store);

        self::assertFalse($this->start(microtime(true) + 60)->success);
        self::assertFailed($this->file(), FileFailure::NOT_SAVED);
    }

    public function testAnErrorInTheRequestLeavesAFailedFileThatKeepsItsText(): void
    {
        $this->file()->setFileText('text');
        $this->onStore = static fn () => throw new \RuntimeException('storage is down');

        $outcome = $this->start(microtime(true) + 60);

        self::assertFalse($outcome->success);
        self::assertFailed($this->file(), FileFailure::NOT_SAVED);
        self::assertSame('text', $this->file()->getFileText());
    }

    /**
     * Somebody changed the file in the office editor while a request puts the
     * version before into the index, and the new one is read before that
     * request is through.
     */
    public function testAVersionSavedDuringTheRequestTakesThePlaceOfTheOneBefore(): void
    {
        $second = null;
        $this->onStore = function () use (&$second): void {
            $this->onStore = null;
            $this->saveInTheEditor();
            $this->hasText = true;
            $second = $this->start(microtime(true) + 60, 'The new text.');
        };

        self::assertFalse($this->start(microtime(true) + 60)->success);
        self::assertTrue($second?->pending, 'It waits until the other one has let go of the file.');
        $this->work();

        self::assertSame(['The new text.'], array_column($this->entries(), 0));
        self::assertSame(['vectorized', 1], [$this->file()->getStatus(), $this->file()->getChunkCount()]);
    }

    /**
     * Two read the same file, and the one that began later has the newer text.
     * It is put aside while the other one still works, and stays there.
     */
    #[TestWith([60.0])]
    #[TestWith([-1.0])]
    public function testWhatIsLeftOfANewerTextKeepsItsPlace(float $seconds): void
    {
        $newer = null;
        $this->onStore = function () use (&$newer): void {
            $this->onStore = null;
            $this->newText = 'The new text.';
            $newer = $this->start(microtime(true) + 60, $this->newText);
        };

        self::assertFalse($this->start(microtime(true) + $seconds)->success);
        self::assertTrue($newer?->pending);
        self::assertSame('vectorizing', $this->file()->getStatus());
        $this->work();

        self::assertSame(['The new text.'], array_column($this->entries(), 0));
        self::assertSame('vectorized', $this->file()->getStatus());
    }

    /** It was read before the last save, and comes to the index after the new text. */
    public function testATextThatIsOlderThanTheOneOfTheRowIsNotIndexed(): void
    {
        $this->newText = 'The new text.';
        $this->start(microtime(true) + 60, $this->newText);

        self::assertFalse($this->start(microtime(true) + 60)->success);
        self::assertSame(['The new text.'], array_column($this->entries(), 0));
        self::assertSame('vectorized', $this->file()->getStatus());
    }

    /** What the version before has stored after its entries were deleted. */
    public function testAnEditedFileBeginsWithNothingInTheIndex(): void
    {
        (new EditedFileMarks($this->dir))->set('a.txt', new EditedFileMark('r', true, false));
        $this->index = [900 => new VectorChunk(self::USER, self::FILE, 'plans', 0, 900, 1, 1, 'What the file said before.', [0.1])];

        self::assertTrue($this->start(microtime(true) + 60, 'The new text.')->success);

        self::assertSame(['The new text.'], array_column($this->entries(), 0));
    }

    public function testATextThatASaveHasTakenOutOfTheRowIsNotIndexed(): void
    {
        $this->hasText = false;
        $this->file()->setStatus('uploaded');

        self::assertFalse($this->start(microtime(true) + 60)->success);
        self::assertSame(['uploaded', [], []], [$this->file()->getStatus(), $this->index, $this->queue]);
    }

    #[TestWith([60.0])]
    #[TestWith([-1.0])]
    public function testAVersionSavedAtTheVeryEndIsNotCalledSearchable(float $seconds): void
    {
        $this->onRefresh = $this->saveInTheEditor(...);

        $this->start(microtime(true) + $seconds);
        $this->work();

        self::assertSame('uploaded', $this->file()->getStatus());
        self::assertSame([[], []], [$this->indexed, $this->index]);
    }

    /** Else what the version before has stored last is found next to the new text. */
    public function testAWorkerBeginsOnlyOnceTheEntriesOfTheVersionBeforeAreGone(): void
    {
        $this->start(-1.0);
        $this->index[900] = new VectorChunk(self::USER, self::FILE, 'plans', 0, 900, 1, 1, 'What the file said before.', [0.1]);
        $message = $this->queue[0];
        $run = $this->spool()->load('a.txt', self::FILE) ?? self::fail('Nothing was put aside.');
        $run->next = 0;
        $run->offset = 0;
        $run->stored = 0;
        $this->spool()->save('a.txt', $run);
        $this->isDeleted = false;

        try {
            $this->step($message);
            self::fail('The message has to come back.');
        } catch (\RuntimeException) {
            self::assertSame('vectorizing', $this->file()->getStatus());
        }
        $this->isDeleted = true;
        $this->work();

        self::assertArrayNotHasKey(900, $this->index);
        self::assertSame('vectorized', $this->file()->getStatus());
    }

    /** It comes between the last look of the worker and the moment it cleans up. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testARunThatEndsLeavesWhatANewerRequestHasPutAside(bool $isGivenUp): void
    {
        $store = new class extends InMemoryStore {
            public ?\Closure $beforeBegin = null;

            public function save(Key $key): void
            {
                if (str_starts_with((string) $key, 'file-index-begin-') && null !== $this->beforeBegin) {
                    [$before, $this->beforeBegin] = [$this->beforeBegin, null];
                    $before();
                }
                parent::save($key);
            }
        };
        $this->locks = new LockFactory($store);
        $this->start(-1.0);
        $this->modelAnswers = !$isGivenUp;
        $newer = null;
        $comes = function () use (&$newer): void {
            $this->newText = 'The new text.';
            $newer = $this->start(microtime(true) + 60, $this->newText);
        };
        if ($isGivenUp) {
            $run = $this->spool()->load('a.txt', self::FILE) ?? self::fail('Nothing was put aside.');
            $run->attempts = 4;
            $this->spool()->save('a.txt', $run);
        }
        $store->beforeBegin = $comes;

        $this->step(array_shift($this->queue) ?? self::fail('No worker was asked.'));
        self::assertTrue($newer?->pending, 'It waits until the worker has let go of the file.');
        self::assertSame('vectorizing', $this->file()->getStatus());
        $this->modelAnswers = true;
        $this->work();

        self::assertSame(['The new text.'], array_column($this->entries(), 0));
        self::assertSame('vectorized', $this->file()->getStatus());
    }

    /** The same bytes, read again with another result. */
    public function testATextThatIsReplacedAtTheVeryEndIsNotCalledSearchable(): void
    {
        $this->onRefresh = function (): void {
            $this->newText = 'The new text.';
        };

        self::assertFalse($this->start(microtime(true) + 60)->success);
        self::assertSame(['vectorizing', []], [$this->file()->getStatus(), $this->index]);
    }

    /** An upload without a source in a cloud can be replaced as well. The file of the one before goes a moment later. */
    public function testAnUploadReplacedAtTheVeryEndIsNotCalledSearchable(): void
    {
        $this->onRefresh = function (): void {
            $this->path = 'b.txt';
            $this->file()->setFilePath('b.txt')->setStatus('uploaded');
        };

        $this->start(microtime(true) + 60);

        self::assertSame('uploaded', $this->file()->getStatus());
    }

    public function testAnEmptiedFileLeavesTheIndexOnceNobodyWorksOnIt(): void
    {
        (new EditedFileMarks($this->dir))->set('a.txt', new EditedFileMark('r', true, false));
        $this->index = [900 => new VectorChunk(self::USER, self::FILE, 'plans', 0, 900, 1, 1, 'What the file said before.', [0.1])];
        $somebody = $this->locks->createLock('file-index-'.self::FILE);
        $somebody->acquire();

        self::assertFalse($this->indexer()->clear($this->file(), static fn (): bool => true));
        $somebody->release();
        self::assertFalse($this->indexer()->clear($this->file(), static fn (): bool => false));
        self::assertCount(1, $this->index);

        self::assertTrue($this->indexer()->clear($this->file(), static fn (): bool => true));
        self::assertSame([], $this->index);
    }

    private function saveInTheEditor(): void
    {
        self::assertTrue(FileHelper::replaceFile($this->dir.'/a.txt', (string) file_get_contents($this->dir.'/a.txt')));
        $this->file()->setStatus('uploaded')->setVectorState(File::VECTOR_STATE_NONE);
        $this->hasText = false;
    }

    private static function assertFailed(File $file, string $code): void
    {
        self::assertSame('extracted', $file->getStatus());
        self::assertSame(File::VECTOR_STATE_FAILED, $file->getVectorState());
        self::assertSame($code, $file->getFailure());
    }

    private function start(float $until, ?string $text = null, ?string $version = null): IndexOutcome
    {
        $this->file()->setSourceEtag($version)->setSourceId(null === $version ? null : 'doc-1');
        $text ??= implode("\n", array_map(static fn (int $i): string => "Line $i ".str_repeat(\chr(97 + $i % 26), 60), range(1, 400)));

        return $this->indexer()->index($this->file(), new IndexRequest($text, self::USER, 'plans', 0, until: $until), $version);
    }

    /** Every message the queue gets, one after the other. */
    private function work(): int
    {
        for ($runs = 0; [] !== $this->queue && $runs < 50; ++$runs) {
            $this->step(array_shift($this->queue));
        }
        self::assertLessThan(50, $runs, 'a run always ends');

        return $runs;
    }

    private function step(IndexFileChunks $message): void
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturnCallback(fn (): ?File => $this->file);
        $events = new EventDispatcher();
        $events->addListener(FileIndexed::class, function (FileIndexed $event): void {
            $this->indexed[] = $event;
        });

        (new IndexStep($this->vectors(), $this->storage(), $this->spool(), $this->rows(), $files, $this->completion(), $this->bus(), $events, new NullLogger()))
            ->run($message->userId, $message->fileId, $message->token, $message->step);
    }

    private function file(): File
    {
        return $this->file ?? self::fail('the file is gone');
    }

    /** @return array<int, array{string, int, int}> */
    private function entries(): array
    {
        ksort($this->index);

        return array_map(static fn (VectorChunk $chunk): array => [$chunk->text, $chunk->startLine, $chunk->endLine], $this->index);
    }

    /** @return list<string> */
    private function storedNames(): array
    {
        return array_map(basename(...), glob($this->dir.'/*') ?: []);
    }

    private function indexer(): FileIndexer
    {
        return new FileIndexer($this->vectors(), $this->storage(), $this->spool(), $this->rows(), $this->completion(), $this->bus(), $this->createStub(EntityManagerInterface::class), new NullLogger());
    }

    private function files(): FileStorageService
    {
        $files = $this->createStub(FileStorageService::class);
        $files->method('getAbsolutePath')->willReturnCallback(fn (string $path): string => $this->dir.'/'.$path);
        $files->method('deleteFile')->willReturnCallback(fn (string $path): bool => unlink($this->dir.'/'.$path));

        return $files;
    }

    private function spool(): IndexSpool
    {
        return new IndexSpool($this->files());
    }

    private function completion(): IndexCompletion
    {
        return new IndexCompletion($this->files(), $this->storage(), $this->spool(), $this->rows(), new EditedFileMarks($this->dir), $this->createStub(RateLimitService::class), $this->createStub(UserRepository::class), $this->locks, $this->database(), new NullLogger());
    }

    private function database(): EntityManagerInterface
    {
        $database = $this->createStub(EntityManagerInterface::class);
        $database->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $database->method('refresh')->willReturnCallback(function (): void {
            [$change, $this->onRefresh] = [$this->onRefresh, null];
            null === $change || $change();
        });

        return $database;
    }

    private function rows(): FileIndexingQuery
    {
        $rows = $this->createStub(FileIndexingQuery::class);
        $rows->method('find')->willReturnCallback(fn (): ?FileIndexingRow => null === $this->file ? null : new FileIndexingRow(self::USER, $this->path, $this->file->getStatus(), $this->folder));
        $rows->method('holds')->willReturnCallback(fn (int $id, string $text): bool => $this->hasText && $text === ($this->newText ?? $text));

        return $rows;
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            self::assertInstanceOf(IndexFileChunks::class, $message);
            $this->queue[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }

    private function storage(): VectorStorageFacade
    {
        $storage = $this->createStub(VectorStorageFacade::class);
        $storage->method('getProviderName')->willReturnCallback(fn (): string => $this->store);
        $storage->method('storeChunkBatch')->willReturnCallback(function (array $chunks): int {
            null === $this->onStore || ($this->onStore)($chunks);
            if (!$this->storeTakes) {
                return 0;
            }
            foreach ($chunks as $chunk) {
                if ($this->rowsAreAppended) {
                    $this->index[] = $chunk;
                } else {
                    $this->index[$chunk->chunkIndex] = $chunk;
                }
            }

            return \count($chunks);
        });
        $storage->method('deleteByFile')->willReturnCallback(function (int $user, int $file, bool $orFail = false): int {
            if (!$this->isDeleted) {
                return $orFail ? throw new \RuntimeException('The vector store did not delete') : 0;
            }
            $this->index = [];

            return 1;
        });
        $storage->method('keepFirstChunks')->willReturnCallback(function (int $user, int $file, int $keep): int {
            if (!$this->rowsAreAppended) {
                return 0;
            }
            $dropped = \count($this->index) - $keep;
            $this->index = \array_slice($this->index, 0, $keep);

            return $dropped;
        });
        $storage->method('updateGroupKey')->willReturnCallback(function (int $user, int $file, string $folder): int {
            $this->index = array_map(static fn (VectorChunk $c): VectorChunk => new VectorChunk($c->userId, $c->fileId, $folder, $c->fileType, $c->chunkIndex, $c->startLine, $c->endLine, $c->text, $c->vector), $this->index);

            return \count($this->index);
        });

        return $storage;
    }

    private function vectors(): VectorizationService
    {
        $model = $this->createStub(Model::class);
        $model->method('getProviderId')->willReturn('bge-m3');
        $model->method('getService')->willReturn('ollama');
        $models = $this->createStub(EntityRepository::class);
        $models->method('find')->willReturn($model);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(fn (string $class): EntityRepository => str_ends_with($class, 'Model') ? $models : $this->createStub(EntityRepository::class));
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getDefaultModel')->willReturn(99);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('embedBatch')->willReturnCallback(fn (array $texts): array => [
            'embeddings' => ++$this->batches && $this->modelAnswers && [] === array_intersect($texts, $this->refusedTexts) ? array_fill(0, \count($texts), array_fill(0, 1024, 0.1)) : throw new \RuntimeException('model is away'),
            'usage' => ['prompt_tokens' => 1, 'total_tokens' => 1],
        ]);
        $ai->method('embed')->willReturnCallback(fn (string $text): array => $this->modelAnswers && !\in_array($text, $this->refusedTexts, true)
            ? ['embedding' => array_fill(0, 1024, 0.1), 'usage' => ['prompt_tokens' => 1, 'total_tokens' => 1]]
            : throw new \RuntimeException('model is away'));

        return new VectorizationService($ai, new TextChunker(500, 50, 100), $config, $this->storage(), $this->createStub(RateLimitService::class), $em, new NullLogger());
    }
}
