<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\InFile;

use App\Entity\DocumentRevision;
use App\Entity\File;
use App\Entity\Message;
use App\Repository\FileRepository;
use App\Service\Document\ChatToolLoop;
use App\Service\Document\ChatToolLoopResult;
use App\Service\Document\DocumentCopyStore;
use App\Service\Document\DocumentEditCoordinator;
use App\Service\Document\DocumentEditResult;
use App\Service\Document\DocumentKind;
use App\Service\Document\DocumentToolsConfig;
use App\Service\Document\Import\DocumentImporter;
use App\Service\Document\Import\ImportFidelityReport;
use App\Service\Document\InFile\OfficeText;
use App\Service\Document\Model\WordBlock;
use App\Service\Document\Model\WordModel;
use App\Service\Document\Persist\DocumentRevisionService;
use App\Service\Document\Persist\DocumentTextProjector;
use App\Service\Document\Render\DocumentRenderer;
use App\Service\Document\Serializer\DocumentModelSerializer;
use App\Service\Document\Tool\DocumentSession;
use App\Service\Document\Tool\InsertBlockTool;
use App\Service\Document\Tool\RebuildDocumentTool;
use App\Service\Document\Tool\ReplaceTextTool;
use App\Service\File\UserUploadPathBuilder;
use App\Tests\Support\OfficeFileFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/** An edit of a file somebody uploaded, in a document turn and through the tool of the chat. */
final class UploadedFileEditTest extends TestCase
{
    private string $dir;
    private string $original;

    /** @var list<array{kind: string, shown: string}> what the model got in each run */
    private array $runs = [];

    /** @var list<\Closure(DocumentSession): string> what the model does in each run, and its answer */
    private array $model = [];
    private ?string $known = null;
    private bool $isFinished = true;
    private bool $isReadable = true;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/uploaded-edit-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        rename(OfficeFileFixture::word($this->dir), $this->dir.'/offer.docx');
        $this->original = (string) file_get_contents($this->dir.'/offer.docx');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheTextChangesInACopyOfTheFile(bool $fromTheChatTool): void
    {
        $this->model = [static function (DocumentSession $session): string {
            $session->record((new ReplaceTextTool())->execute($session, ['search' => '1200 EUR', 'replace' => '1350 EUR']));

            return 'The price is 1350 EUR now.';
        }];
        $result = $this->edit($fromTheChatTool);

        self::assertSame(DocumentKind::TEXT_IN_FILE, $this->runs[0]['kind']);
        self::assertStringContainsString("## Body\n[1 Heading1] Offer\n[2] The price is 1200 EUR, paid in May.\n[3] Boat | [4] 1200 EUR\n[5] Oars | [6] 40 EUR\n", $this->runs[0]['shown']);
        self::assertStringContainsString("\n\n## Header\n[", $this->runs[0]['shown']);
        self::assertStringContainsString('The price is 1350 EUR now.', $result->content);
        self::assertSame([false, null], [$result->fidelityLossy, $result->version]);
        $copy = $result->file;
        self::assertNotNull($copy);
        self::assertNotSame('offer.docx', $copy->getFilePath());
        self::assertSame(['offer.docx', 'docx', 2, 'generated'], [$copy->getFileName(), $copy->getFileType(), $copy->getUserId(), $copy->getStatus()]);
        self::assertStringContainsString('The price is 1350 EUR, paid in May.', $copy->getFileText());
        self::assertSame(filesize($this->dir.'/'.$copy->getFilePath()), $copy->getFileSize());
        self::assertStringContainsString('1350 EUR', (string) OfficeText::open($this->dir.'/'.$copy->getFilePath())?->plain());
        self::assertSame($this->original, file_get_contents($this->dir.'/offer.docx'), 'The uploaded file stays as it was.');
    }

    /** A new table is not text: the file is built anew, as it was for every change before, and the answer says what is lost. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAChangeThatIsNotAboutTextRebuildsTheFile(bool $fromTheChatTool): void
    {
        $this->model = [
            static function (DocumentSession $session): string {
                $session->record((new ReplaceTextTool())->execute($session, ['search' => 'Offer', 'replace' => 'Our offer']));
                $session->record((new RebuildDocumentTool())->execute($session, ['why' => 'a table']));

                return 'ok';
            },
            static function (DocumentSession $session): string {
                $session->record((new InsertBlockTool())->execute($session, ['type' => 'paragraph', 'text' => 'As of today']));

                return 'Added a table.';
            },
        ];
        $result = $this->edit($fromTheChatTool);

        self::assertSame([DocumentKind::TEXT_IN_FILE, DocumentKind::DOCX], array_column($this->runs, 'kind'));
        self::assertStringContainsString('From the importer', $this->runs[1]['shown']);
        self::assertSame([true, 1], [$result->fidelityLossy, $result->version]);
        self::assertSame(['tokens' => 22, 'model' => 'm'], $result->usage, 'Both runs were paid for.');
        self::assertSame('0.020000', $result->facadeChargedCost);
        self::assertNotNull($result->file);
        self::assertNotSame('offer.docx', $result->file->getFilePath());
        self::assertSame($this->original, file_get_contents($this->dir.'/offer.docx'), 'What is lost in the copy is still in the uploaded file.');
    }

    /** A later edit of a copy that has to be built anew still stores another copy. */
    public function testARebuildOfACopyDoesNotOverwriteTheCopyItWasMadeFrom(): void
    {
        $this->model = [
            static function (DocumentSession $session): string {
                $session->record((new RebuildDocumentTool())->execute($session, ['why' => 'a table']));

                return 'ok';
            },
            static function (DocumentSession $session): string {
                $session->record((new InsertBlockTool())->execute($session, ['type' => 'paragraph', 'text' => 'As of today']));

                return 'Added a table.';
            },
        ];
        $file = (new File())->setUserId(2)->setFileName('offer.docx')->setFileType('docx')->setFilePath('offer.docx')->setSource('generated');
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 7);
        $message = new Message();
        $message->setUserId(2);
        $message->addFile($file);
        $result = $this->coordinator()->editCopy($file, $message, [['role' => 'user', 'content' => 'Add a table.']], []);

        self::assertNotNull($result?->file);
        self::assertNotSame('offer.docx', $result->file->getFilePath());
        self::assertSame($this->original, file_get_contents($this->dir.'/offer.docx'));
    }

    /** A file the chat made has a history of versions, and our model knows all of it. */
    public function testAFileOfOurOwnModelIsChangedAsBefore(): void
    {
        $this->known = 'model';
        $this->model = [static fn (DocumentSession $session): string => 'Nothing to change.'];
        $this->edit(true);

        self::assertSame([DocumentKind::DOCX], array_column($this->runs, 'kind'));
    }

    /** An older version of the app changed an upload in place and kept a history of it. It is still the file of the person. */
    public function testAnUploadWithAHistoryIsNotOverwrittenEither(): void
    {
        $this->known = 'model';
        $this->model = [static function (DocumentSession $session): string {
            $session->record((new InsertBlockTool())->execute($session, ['type' => 'paragraph', 'text' => 'As of today']));

            return 'Added a line.';
        }];
        $result = $this->edit(false);

        self::assertNotNull($result->file);
        self::assertNotSame('offer.docx', $result->file->getFilePath());
        self::assertSame($this->original, file_get_contents($this->dir.'/offer.docx'));
    }

    /** What is there so far is given to the person, and nobody takes it for the whole. */
    public function testAnEditALimitEndedIsNotTakenForComplete(): void
    {
        $this->model = [static function (DocumentSession $session): string {
            $session->record((new ReplaceTextTool())->execute($session, ['search' => '1200 EUR', 'replace' => '1350 EUR']));

            return '';
        }];
        $this->isFinished = false;

        self::assertStringContainsString('so a part of it may be missing', $this->edit(false)->content);
        $this->runs = [];
        self::assertFalse($this->edit(true)->isComplete);
    }

    /** Only the text was changed then, and the table the person asked for is not in it. */
    public function testWithoutTheRebuildThatWasAskedForThereIsNoFile(): void
    {
        $this->isReadable = false;
        $this->model = [static function (DocumentSession $session): string {
            $session->record((new ReplaceTextTool())->execute($session, ['search' => '1200 EUR', 'replace' => '1350 EUR']));
            $session->record((new RebuildDocumentTool())->execute($session, ['why' => 'a table']));

            return 'ok';
        }];

        self::assertNull($this->ask(true));
        $this->runs = [];
        self::assertNull($this->ask(false));
    }

    public function testAnAnswerWithoutAChangeMakesNoFile(): void
    {
        $this->model = [static function (DocumentSession $session): string {
            $session->record((new ReplaceTextTool())->execute($session, ['search' => '999 EUR', 'replace' => '1 EUR']));

            return 'There is no price of 999 EUR.';
        }];
        $result = $this->edit(true);

        self::assertNull($result->file);
        self::assertSame('There is no price of 999 EUR.', $result->content);
    }

    private function edit(bool $fromTheChatTool): DocumentEditResult
    {
        $result = $this->ask($fromTheChatTool);
        self::assertNotNull($result);

        return $result;
    }

    private function ask(bool $fromTheChatTool): ?DocumentEditResult
    {
        $file = (new File())->setUserId(2)->setFileName('offer.docx')->setFileType('docx')->setFilePath('offer.docx');
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 7);
        $message = new Message();
        $message->setUserId(2);
        $message->setText('Change the price to 1350 EUR.');
        $message->addFile($file);
        $ask = [['role' => 'user', 'content' => 'Change the price to 1350 EUR.']];

        return $fromTheChatTool ? $this->coordinator()->editCopy($file, $message, $ask, []) : $this->coordinator()->run($ask, $message, []);
    }

    private function coordinator(): DocumentEditCoordinator
    {
        $loop = $this->createStub(ChatToolLoop::class);
        $loop->method('run')->willReturnCallback(function (array $messages, DocumentSession $session): ChatToolLoopResult {
            self::assertSame(2, $session->filesOwnerId);
            $shown = end($messages);
            $this->runs[] = ['kind' => $session->kind(), 'shown' => \is_array($shown) ? (string) $shown['content'] : ''];

            return new ChatToolLoopResult($this->model[\count($this->runs) - 1]($session), $session, ['tokens' => 11, 'model' => 'm'], true, '0.010000', true, $this->isFinished);
        });
        $importer = $this->createStub(DocumentImporter::class);
        $importer->method('import')->willReturnCallback(fn (): ?array => !$this->isReadable ? null : [
            'model' => new WordModel([new WordBlock('p_1', WordBlock::TYPE_PARAGRAPH, ['text' => 'From the importer'])]),
            'report' => ImportFidelityReport::lossy([]),
        ]);
        $revision = (new DocumentRevision())->setVersion(1)->setModel((string) $this->known)->setBinarySha('opened');
        $revisions = $this->createStub(DocumentRevisionService::class);
        $revisions->method('append')->willReturn($revision);
        $revisions->method('latestFor')->willReturn(null === $this->known ? null : $revision);
        $revisions->method('currentBinarySha')->willReturn('opened');
        $serializer = $this->createStub(DocumentModelSerializer::class);
        $serializer->method('decode')->willReturn(new WordModel([]));
        $renderer = $this->createStub(DocumentRenderer::class);
        $renderer->method('render')->willReturnCallback(static function (WordModel $model, string $path): string {
            file_put_contents($path, 'built anew');

            return 'docx';
        });

        return new DocumentEditCoordinator(
            $this->createStub(DocumentToolsConfig::class),
            $loop,
            $revisions,
            $importer,
            $serializer,
            new DocumentTextProjector(),
            $this->createStub(FileRepository::class),
            new DocumentCopyStore(new UserUploadPathBuilder(), $renderer, new DocumentTextProjector(), $this->createStub(EntityManagerInterface::class), $this->dir),
            new NullLogger(),
            $this->dir,
        );
    }
}
