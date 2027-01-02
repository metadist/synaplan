<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Persist;

use App\Entity\DocumentRevision;
use App\Entity\File;
use App\Repository\DocumentRevisionRepository;
use App\Service\Document\DocumentToolsConfig;
use App\Service\Document\Model\WordModel;
use App\Service\Document\Persist\DocumentReplacedException;
use App\Service\Document\Persist\DocumentRevisionService;
use App\Service\Document\Persist\DocumentTextProjector;
use App\Service\Document\Render\DocumentRenderer;
use App\Service\Document\Serializer\DocumentModelSerializer;
use App\Service\File\FileHelper;
use App\Service\File\Office\EditedFileMarks;
use App\Service\Office\Wopi\EditedFileQueue;
use App\Service\Office\Wopi\StoredDocumentWrite;
use App\Service\Office\Wopi\WopiLockStore;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;

/** A version and the bytes it is about, while others save the same file in the editor. */
final class DocumentRevisionWriteTest extends TestCase
{
    private string $dir;
    private File $file;
    private LockFactory $locks;

    /** @var list<DocumentRevision> */
    private array $recorded = [];

    private ?\Closure $whileRendered = null;
    private ?\Closure $whenRecorded = null;
    /** What somebody else has written into the row before it is locked. */
    private ?\Closure $onRefresh = null;
    private LoggerInterface $log;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/revision-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir.'/offer.docx', 'opened');
        $this->file = (new File())->setUserId(4)->setFileName('offer.docx')->setFileType('docx')->setFilePath('offer.docx');
        (new \ReflectionProperty(File::class, 'id'))->setValue($this->file, 9);
        $this->locks = new LockFactory(new InMemoryStore());
        $this->log = new NullLogger();
    }

    /** Else a save in between is recorded as what the model knows, and its changes are lost with the next edit. */
    public function testTheRecordIsAboutTheBytesThatWereWrittenAndNobodySavesInBetween(): void
    {
        $revision = $this->service()->write($this->file, new WordModel(), 'Changed the price', hash('sha256', 'opened'));

        self::assertNotNull($revision);
        self::assertSame([$revision], $this->recorded);
        self::assertSame(hash('sha256', 'written'), $revision->getBinarySha());
        self::assertSame(['written', 7], [file_get_contents($this->dir.'/offer.docx'), $this->file->getFileSize()]);
        self::assertTrue($this->locks->createLock('wopi-file:9')->acquire(), 'The next save may come now.');
    }

    public function testAFileThatWasSavedMeanwhileStaysAsItIs(): void
    {
        file_put_contents($this->dir.'/offer.docx', 'saved in the editor');

        self::assertNull($this->service()->write($this->file, new WordModel(), 'Changed the price', hash('sha256', 'opened')));
        self::assertSame('saved in the editor', file_get_contents($this->dir.'/offer.docx'));
        self::assertSame([], $this->recorded);
    }

    /** Who restores a version wants to have it, whatever is stored now. */
    public function testARestoredVersionReplacesWhateverIsStored(): void
    {
        file_put_contents($this->dir.'/offer.docx', 'saved in the editor');

        self::assertSame($this->file, $this->service()->restore($this->file, 1));
        self::assertSame('written', file_get_contents($this->dir.'/offer.docx'));
        self::assertSame([hash('sha256', 'written'), 'Restored version 1'], [$this->recorded[0]->getBinarySha(), $this->recorded[0]->getSummary()]);
    }

    /** It is stored in a place of its own, and the one before is still there for a moment. */
    public function testAFileThatACloudHasReplacedMeanwhileIsNotWrittenToItsOldPlace(): void
    {
        $this->onRefresh = fn () => $this->file->setFilePath('offer-2.docx');

        self::assertNull($this->service()->write($this->file, new WordModel(), 'Changed the price'));
        $this->file->setFilePath('offer.docx');
        try {
            $this->service()->restore($this->file, 1);
            self::fail('The person must not be told that the version is back.');
        } catch (DocumentReplacedException) {
            self::assertSame([['offer.docx'], 'opened', []], [$this->names(), file_get_contents($this->dir.'/offer.docx'), $this->recorded]);
        }
    }

    public function testTheVersionBeforeIsKeptWhenTheStorageDoesNotTakeItBack(): void
    {
        $this->log = $this->createMock(LoggerInterface::class);
        $this->log->expects(self::once())->method('critical')->with(self::anything(), self::callback(fn (array $context): bool => 'opened' === file_get_contents((string) $context['kept'])));
        $this->whenRecorded = function (): never {
            // A folder that is not empty: nothing takes its place.
            unlink($this->dir.'/offer.docx');
            mkdir($this->dir.'/offer.docx');
            touch($this->dir.'/offer.docx/in-the-way');

            throw new \RuntimeException('no');
        };

        try {
            $this->service()->write($this->file, new WordModel(), 'Changed the price');
            self::fail('The caller has to know.');
        } catch (\RuntimeException) {
            self::assertSame('opened', file_get_contents(FileHelper::besidePath($this->dir.'/offer.docx', 'old')));
        }
    }

    /** Somebody may open the file or read its text at this moment. */
    public function testTheStoredFileIsWholeWhileTheNewVersionIsMade(): void
    {
        file_put_contents($this->dir.'/offer.docx', 'opened');
        $this->whileRendered = function (string $path): void {
            file_put_contents($path, 'half');
            self::assertSame('opened', file_get_contents($this->dir.'/offer.docx'));
        };

        self::assertNotNull($this->service()->write($this->file, new WordModel(), 'Changed the price'));
        self::assertSame(['offer.docx'], $this->names());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAVersionThatCouldNotBeMadeOrRecordedLeavesTheOneBefore(bool $isMade): void
    {
        file_put_contents($this->dir.'/offer.docx', 'opened');
        $fails = static fn () => throw new \RuntimeException('no');
        $this->whileRendered = $isMade ? null : $fails;
        $this->whenRecorded = $isMade ? $fails : null;

        try {
            $this->service()->write($this->file, new WordModel(), 'Changed the price');
            self::fail('The caller has to know.');
        } catch (\RuntimeException) {
            self::assertSame('opened', file_get_contents($this->dir.'/offer.docx'));
            self::assertSame(['offer.docx'], $this->names());
        }
    }

    /** Else a version saved right after it is taken back along with the one that failed. */
    public function testTheFileIsTheOneBeforeWhenTheNextSaveMayCome(): void
    {
        $store = new class extends InMemoryStore {
            public ?\Closure $onRelease = null;

            public function delete(Key $key): void
            {
                parent::delete($key);
                null === $this->onRelease || ($this->onRelease)();
            }
        };
        $this->locks = new LockFactory($store);
        $atRelease = [];
        $store->onRelease = function () use (&$atRelease): void {
            $atRelease[] = file_get_contents($this->dir.'/offer.docx');
        };
        $this->whenRecorded = static fn () => throw new \RuntimeException('no');

        try {
            $this->service()->write($this->file, new WordModel(), 'Changed the price');
            self::fail('The caller has to know.');
        } catch (\RuntimeException) {
            self::assertSame(['opened'], $atRelease);
        }
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_values(array_diff((array) scandir($this->dir), ['.', '..']));
    }

    private function service(): DocumentRevisionService
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $revision): void {
            self::assertInstanceOf(DocumentRevision::class, $revision);
            self::assertFalse($this->locks->createLock('wopi-file:9')->acquire(), 'A save has to wait until this is recorded.');
            ($this->whenRecorded ?? static fn () => null)();
            $this->recorded[] = $revision;
        });
        $em->method('refresh')->willReturnCallback(fn () => null === $this->onRefresh ? null : ($this->onRefresh)());
        $revisions = $this->createStub(DocumentRevisionRepository::class);
        $revisions->method('findVersion')->willReturn((new DocumentRevision())->setFileId(9)->setUserId(4)->setVersion(1));
        $renderer = $this->createStub(DocumentRenderer::class);
        $renderer->method('render')->willReturnCallback(function (object $model, string $path): string {
            ($this->whileRendered ?? static fn () => null)($path);
            file_put_contents($path, 'written');

            return 'written';
        });
        $serializer = $this->createStub(DocumentModelSerializer::class);
        $serializer->method('decode')->willReturn(new WordModel());

        return new DocumentRevisionService(
            $revisions,
            $serializer,
            new DocumentTextProjector(),
            $renderer,
            $this->createStub(DocumentToolsConfig::class),
            $em,
            new StoredDocumentWrite(
                new WopiLockStore(new ArrayAdapter(), $this->locks),
                new EditedFileMarks($this->dir),
                new EditedFileQueue($this->createStub(MessageBusInterface::class), new NullLogger()),
                $em,
                $this->log,
            ),
            $this->dir,
        );
    }
}
