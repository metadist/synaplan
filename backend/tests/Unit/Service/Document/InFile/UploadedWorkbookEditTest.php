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
use App\Service\Document\Import\DeckImporter;
use App\Service\Document\Import\DocumentImporter;
use App\Service\Document\Import\SpreadsheetImporter;
use App\Service\Document\Import\WordImporter;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Persist\DocumentRevisionService;
use App\Service\Document\Persist\DocumentTextProjector;
use App\Service\Document\Render\DocumentRenderer;
use App\Service\Document\Render\DocxRenderer;
use App\Service\Document\Render\PptxRendererAdapter;
use App\Service\Document\Render\XlsxRenderer;
use App\Service\Document\Serializer\DocumentModelSerializer;
use App\Service\Document\Tool\AddChartTool;
use App\Service\Document\Tool\AddRowTool;
use App\Service\Document\Tool\AddSheetTool;
use App\Service\Document\Tool\DocumentSession;
use App\Service\Document\Tool\SetCellsTool;
use App\Service\File\Office\FormulaProcess;
use App\Service\File\Office\StructuredTextExtractor;
use App\Service\File\UserUploadPathBuilder;
use App\Tests\Support\WorkbookFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/** An edit of a workbook somebody uploaded, from the file of the message to the file of the answer. */
final class UploadedWorkbookEditTest extends TestCase
{
    private string $dir;
    private string $original;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/uploaded-workbook-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        rename(WorkbookFixture::create($this->dir), $this->dir.'/offer.xlsx');
        $this->original = (string) file_get_contents($this->dir.'/offer.xlsx');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheCellsChangeInACopyOfTheFile(bool $fromTheChatTool): void
    {
        $result = $this->edit($fromTheChatTool, static function (DocumentSession $session): void {
            self::assertSame(DocumentKind::XLSX, $session->kind());
            $session->record((new AddRowTool())->execute($session, ['sheet' => 'Offer 2027', 'row' => 7]));
            $session->record((new SetCellsTool())->execute($session, ['sheet' => 'Offer 2027', 'cells' => [
                ['address' => 'A7', 'value' => 'Glue'],
                ['address' => 'C7', 'value' => 50],
                ['address' => 'D7', 'value' => '=C7*1.2'],
                ['address' => 'C8', 'value' => '=SUM(C4:C7)'],
                ['address' => 'D8', 'value' => '=SUM(D4:D7)'],
            ]]));
        });

        self::assertSame([false, null], [$result->fidelityLossy, $result->version]);
        $copy = $result->file;
        self::assertNotNull($copy);
        self::assertSame(['offer.xlsx', 'xlsx', 2, 'generated'], [$copy->getFileName(), $copy->getFileType(), $copy->getUserId(), $copy->getStatus()]);
        self::assertSame(filesize($this->dir.'/'.$copy->getFilePath()), $copy->getFileSize());
        self::assertStringContainsString('Glue', $copy->getFileText());
        self::assertStringContainsString('=SUM(D4:D7) → 240', $copy->getFileText(), 'The next turn sees what the formulas show.');

        $sheet = $this->part($copy, 'xl/worksheets/sheet1.xml');
        self::assertMatchesRegularExpression('~<c r="D8" s="4"><f>SUM\(D4:D7\)</f><v>240</v></c>~', $sheet);
        self::assertStringContainsString('<c r="A1" s="1" t="s"><v>0</v></c>', $sheet);
        self::assertStringContainsString("<f>'Offer 2027'!D8</f><v>240</v>", $this->part($copy, 'xl/worksheets/sheet2.xml'), 'Another sheet shows the new sum.');
        self::assertSame($this->part(null, 'xl/charts/chart1.xml'), $this->part($copy, 'xl/charts/chart1.xml'));
        self::assertSame($this->original, file_get_contents($this->dir.'/offer.xlsx'), 'The uploaded file stays as it was.');
    }

    /** A chart is more than cells: the file is built anew, and the answer says what is lost. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testWhatIsMoreThanCellsRebuildsTheFile(bool $fromTheChatTool): void
    {
        $result = $this->edit($fromTheChatTool, static function (DocumentSession $session): void {
            $session->record((new AddSheetTool())->execute($session, ['name' => 'Notes']));
            $session->record((new SetCellsTool())->execute($session, ['sheet' => 'Notes', 'cells' => [['address' => 'A1', 'value' => 'Paid']]]));
            $session->record($chart = (new AddChartTool())->execute($session, ['sheet' => 'Offer 2027', 'type' => 'bar', 'title' => 'Price', 'categoriesRange' => 'A4:A6', 'valuesRange' => 'C4:C6']));
            self::assertTrue($chart->ok, $chart->message);
        });

        self::assertSame([true, 1], [$result->fidelityLossy, $result->version]);
        self::assertNotNull($result->file);
        self::assertStringContainsString('Notes', $this->part($result->file, 'xl/workbook.xml'));
        self::assertStringContainsString('Paid', $result->file->getFileText());
        self::assertSame($this->original, file_get_contents($this->dir.'/offer.xlsx'));
        self::assertMatchesRegularExpression('~<f>SUM\(\$B\$2:\$B\$3\)</f><v>30</v>~', $this->part($result->file, 'xl/worksheets/sheet2.xml'), 'The new file has no table, so the formula calls the cells.');
    }

    /** Without an answer the chat would wait for the file for ever. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAFileThatCannotBeWrittenIsNoResult(bool $fromTheChatTool): void
    {
        $renderer = $this->createStub(DocumentRenderer::class);
        $renderer->method('render')->willReturnCallback(static function (SpreadsheetModel $model, string $path): string {
            file_put_contents($path, 'half a file');

            throw new \OutOfBoundsException('no column');
        });
        $chart = static function (DocumentSession $session): void {
            $session->record((new AddChartTool())->execute($session, ['sheet' => 'Offer 2027', 'type' => 'bar', 'title' => 'Price', 'categoriesRange' => 'A4:A6', 'valuesRange' => 'C4:C6']));
        };

        self::assertNull($this->ask($fromTheChatTool, $this->coordinator($chart, $renderer)));
        self::assertSame([$this->dir.'/offer.xlsx'], array_map('strval', array_keys(iterator_to_array((new Finder())->files()->in($this->dir)))));
    }

    public function testANewSheetStandsBesideTheOthers(): void
    {
        $result = $this->edit(true, static function (DocumentSession $session): void {
            $session->record((new AddSheetTool())->execute($session, ['name' => 'Notes']));
            $session->record((new SetCellsTool())->execute($session, ['sheet' => 'Notes', 'cells' => [['address' => 'A1', 'value' => "='Offer 2027'!D7*2"]]]));
        });

        self::assertFalse($result->fidelityLossy);
        self::assertNotNull($result->file);
        self::assertStringContainsString('→ 360', $result->file->getFileText());
        self::assertSame($this->part(null, 'xl/worksheets/sheet1.xml'), $this->part($result->file, 'xl/worksheets/sheet1.xml'));
    }

    public function testAnAnswerWithoutAChangeMakesNoFile(): void
    {
        $result = $this->edit(true, static function (): void {
        });

        self::assertSame([null, false], [$result->file, $result->fidelityLossy]);
    }

    /** @param \Closure(DocumentSession): void $model what the model does */
    private function edit(bool $fromTheChatTool, \Closure $model): DocumentEditResult
    {
        $result = $this->ask($fromTheChatTool, $this->coordinator($model));
        self::assertNotNull($result);

        return $result;
    }

    private function ask(bool $fromTheChatTool, DocumentEditCoordinator $coordinator): ?DocumentEditResult
    {
        $file = (new File())->setUserId(2)->setFileName('offer.xlsx')->setFileType('xlsx')->setFilePath('offer.xlsx');
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 7);
        $message = new Message();
        $message->setUserId(2);
        $message->setText('Add the glue.');
        $message->addFile($file);
        $ask = [['role' => 'user', 'content' => 'Add the glue.']];

        return $fromTheChatTool ? $coordinator->editCopy($file, $message, $ask, []) : $coordinator->run($ask, $message, []);
    }

    /** @param \Closure(DocumentSession): void $model */
    private function coordinator(\Closure $model, ?DocumentRenderer $renderer = null): DocumentEditCoordinator
    {
        $loop = $this->createStub(ChatToolLoop::class);
        $loop->method('run')->willReturnCallback(static function (array $messages, DocumentSession $session) use ($model): ChatToolLoopResult {
            $shown = end($messages);
            self::assertIsArray($shown);
            self::assertStringContainsString('Timber', $shown['content']);
            $model($session);

            return new ChatToolLoopResult('Done.', $session, ['tokens' => 11, 'model' => 'm'], true, '0.010000', true, true);
        });
        $revisions = $this->createStub(DocumentRevisionService::class);
        $revisions->method('append')->willReturn((new DocumentRevision())->setVersion(1));
        $formulas = new FormulaProcess(new NullLogger());
        $renderer ??= new DocumentRenderer(new XlsxRenderer(), new DocxRenderer(), $this->createStub(PptxRendererAdapter::class), $formulas);

        return new DocumentEditCoordinator(
            $this->createStub(DocumentToolsConfig::class),
            $loop,
            $revisions,
            new DocumentImporter(new SpreadsheetImporter(), new WordImporter(), new DeckImporter()),
            $this->createStub(DocumentModelSerializer::class),
            new DocumentTextProjector(),
            $this->createStub(FileRepository::class),
            new DocumentCopyStore(new UserUploadPathBuilder(), $renderer, new DocumentTextProjector(), $formulas, new StructuredTextExtractor(new NullLogger(), $formulas), $this->createStub(EntityManagerInterface::class), $this->dir),
            new NullLogger(),
            $this->dir,
        );
    }

    private function part(?File $file, string $name): string
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->dir.'/'.($file?->getFilePath() ?? 'offer.xlsx')));
        $part = $zip->getFromName($name);
        $zip->close();
        self::assertIsString($part);

        return $part;
    }
}
