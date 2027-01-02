<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office;

use App\Entity\File;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Service\Document\Render\DocumentRenderer;
use App\Service\Document\Render\DocxRenderer;
use App\Service\Document\Render\PptxRendererAdapter;
use App\Service\Document\Render\XlsxRenderer;
use App\Service\File\FileFailure;
use App\Service\File\FileUploadService;
use App\Service\File\Office\FormulaProcess;
use App\Service\File\Presentation\PptxRenderer;
use App\Service\File\UploadRefusal;
use App\Service\Office\NewOfficeDocument;
use App\Service\Office\NewOfficeDocumentRefused;
use App\Service\Office\Wopi\OfficeEditorConfig;
use App\Service\Office\Wopi\WopiFileUpdate;
use PhpOffice\PhpPresentation\IOFactory as PresentationReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpWord\IOFactory as WordReader;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The "New document" button of the library: an empty office file the editor
 * can open, stored like an upload, and found by the search after the first
 * save with a text.
 */
final class NewOfficeDocumentTest extends TestCase
{
    private const FILE_ID = 812;

    /** @var list<array{name: string, mime: string, bytes: string, folder: ?string, level: string}> */
    private array $uploaded = [];

    private File $stored;

    private string $copy;

    protected function setUp(): void
    {
        $this->stored = new File();
        (new \ReflectionProperty(File::class, 'id'))->setValue($this->stored, self::FILE_ID);
        $this->copy = (string) tempnam(sys_get_temp_dir(), 'newdoc_test_');
    }

    protected function tearDown(): void
    {
        @unlink($this->copy);
    }

    #[TestWith(['docx', 'word/document.xml'])]
    #[TestWith(['xlsx', 'xl/workbook.xml'])]
    #[TestWith(['pptx', 'ppt/presentation.xml'])]
    public function testEveryKindIsAnOfficeFileOfThatKind(string $kind, string $mainPart): void
    {
        $result = $this->service()->create($this->user(), $kind, 'Offer', 'Contracts');

        $this->assertSame(['id' => self::FILE_ID, 'filename' => 'Offer.'.$kind, 'file_type' => $kind], array_diff_key($result, ['file_size' => 0]));
        $this->assertCount(1, $this->uploaded);
        $upload = $this->uploaded[0];
        $this->assertSame(['Offer.'.$kind, 'Contracts', FileUploadService::STORE_FOR_WORKER], [$upload['name'], $upload['folder'], $upload['level']]);
        $this->assertStringContainsString('openxmlformats-officedocument', $upload['mime']);

        file_put_contents($this->copy, $upload['bytes']);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->copy));
        $this->assertNotFalse($zip->locateName('[Content_Types].xml'));
        $this->assertNotFalse($zip->locateName($mainPart));
        $zip->close();
    }

    public function testTheLibrariesOfEachKindOpenTheEmptyFile(): void
    {
        $service = $this->service();

        $service->create($this->user(), 'docx', 'Letter', null);
        file_put_contents($this->copy, $this->uploaded[0]['bytes']);
        $this->assertCount(1, WordReader::load($this->copy)->getSections());

        $service->create($this->user(), 'xlsx', 'Budget', null);
        file_put_contents($this->copy, $this->uploaded[1]['bytes']);
        $this->assertSame(1, (new XlsxReader())->load($this->copy)->getSheetCount());

        $service->create($this->user(), 'pptx', 'Pitch', null);
        file_put_contents($this->copy, $this->uploaded[2]['bytes']);
        $this->assertSame(1, PresentationReader::load($this->copy)->getSlideCount());
    }

    /** The state a searchable file has after it was saved empty in the editor: the next save with a text is indexed. */
    public function testTheNewFileIsFoundOnceItHasAText(): void
    {
        $this->service()->create($this->user(), 'docx', 'Offer', null);

        $this->assertSame(
            ['extracted', File::VECTOR_STATE_FAILED, FileFailure::EMPTY_DOCUMENT, 0, ''],
            [$this->stored->getStatus(), $this->stored->getVectorState(), $this->stored->getFailure(), $this->stored->getChunkCount(), $this->stored->getFileText()],
        );
        $this->assertTrue(WopiFileUpdate::isSearchable($this->stored));
    }

    #[TestWith(['  Offer   for the kitchen ', 'Offer for the kitchen.docx'])]
    #[TestWith(['plan.docx', 'plan.docx'])]
    #[TestWith(['Plan.DOCX', 'Plan.docx'])]
    #[TestWith(['../../etc/passwd', 'etc passwd.docx'])]
    #[TestWith(["a\tb\nc", 'a b c.docx'])]
    #[TestWith(['.hidden', 'hidden.docx'])]
    #[TestWith(['Q1: "plan" <draft>?', 'Q1 plan draft.docx'])]
    #[TestWith(['Ángebot – Küche', 'Ángebot – Küche.docx'])]
    public function testTheNameBecomesAFileName(string $typed, string $expected): void
    {
        $this->service()->create($this->user(), 'docx', $typed, null);

        $this->assertSame($expected, $this->uploaded[0]['name']);
    }

    #[TestWith([''])]
    #[TestWith(['   '])]
    #[TestWith(['...'])]
    #[TestWith(['/\\'])]
    #[TestWith(['.docx'])]
    public function testADocumentNeedsAName(string $typed): void
    {
        $this->assertRefused(400, null, fn () => $this->service()->create($this->user(), 'docx', $typed, null));
        $this->assertSame([], $this->uploaded);
    }

    public function testANameHasALimit(): void
    {
        $this->service()->create($this->user(), 'docx', str_repeat('ä', NewOfficeDocument::MAX_NAME_LENGTH), null);
        $this->assertCount(1, $this->uploaded);

        $this->assertRefused(400, null, fn () => $this->service()->create($this->user(), 'docx', str_repeat('ä', NewOfficeDocument::MAX_NAME_LENGTH + 1), null));
    }

    #[TestWith(['pdf'])]
    #[TestWith(['DOCX'])]
    #[TestWith(['text_in_file'])]
    #[TestWith([''])]
    public function testOnlyTheThreeKinds(string $kind): void
    {
        $this->assertRefused(400, null, fn () => $this->service()->create($this->user(), $kind, 'Offer', null));
        $this->assertSame([], $this->uploaded);
    }

    public function testAProjectKeepsItsFolder(): void
    {
        $this->assertRefused(400, null, fn () => $this->service()->create($this->user(), 'docx', 'Offer', 'project:0b6f3f0e-52a1-4c06-9d1f-3f1f0c6a9e11'));
        $this->assertRefused(400, null, fn () => $this->service()->create($this->user(), 'docx', 'Offer', str_repeat('f', NewOfficeDocument::MAX_FOLDER_LENGTH + 1)));
        $this->assertSame([], $this->uploaded);
    }

    public function testNoFolderIsTheTopOfTheLibrary(): void
    {
        $this->service()->create($this->user(), 'docx', 'Offer', '  ');

        $this->assertNull($this->uploaded[0]['folder']);
    }

    public function testWithoutTheEditorThereIsNothingToMake(): void
    {
        $this->assertRefused(404, null, fn () => $this->service(editorOn: false)->create($this->user(), 'docx', 'Offer', null));
        $this->assertSame([], $this->uploaded);
    }

    public function testAFullLibrarySaysSo(): void
    {
        $refusal = ['filename' => 'Offer.docx', 'error' => 'Your storage is full.', 'code' => UploadRefusal::STORAGE_FULL];

        $e = $this->assertRefused(422, UploadRefusal::STORAGE_FULL, fn () => $this->service(refusal: $refusal)->create($this->user(), 'docx', 'Offer', null));
        $this->assertSame('Your storage is full.', $e->getMessage());
    }

    private function assertRefused(int $status, ?string $code, callable $create): NewOfficeDocumentRefused
    {
        try {
            $create();
        } catch (NewOfficeDocumentRefused $e) {
            $this->assertSame([$status, $code], [$e->status, $e->refusal]);

            return $e;
        }
        $this->fail('The document was made.');
    }

    /** @param array{filename: string, error: string, code: string}|null $refusal */
    private function service(bool $editorOn = true, ?array $refusal = null): NewOfficeDocument
    {
        $logger = new NullLogger();
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('uploadBatch')->willReturnCallback(function (array $files, User $user, ?string $folder, string $level) use ($refusal): array {
            $file = $files[0];
            \assert($file instanceof UploadedFile);
            $this->uploaded[] = [
                'name' => $file->getClientOriginalName(),
                'mime' => $file->getClientMimeType(),
                'bytes' => (string) file_get_contents($file->getPathname()),
                'folder' => $folder,
                'level' => $level,
            ];
            if (null !== $refusal) {
                return ['success' => false, 'files' => [], 'errors' => [$refusal], 'total_time_ms' => 0, 'process_level' => $level];
            }
            $this->stored->setFileName($file->getClientOriginalName());
            $this->stored->setFileType($file->getClientOriginalExtension());
            $this->stored->setFileSize((int) $file->getSize());
            $this->stored->setStatus('uploaded');

            return ['success' => true, 'files' => [['success' => true, 'id' => self::FILE_ID]], 'errors' => [], 'total_time_ms' => 0, 'process_level' => $level];
        });
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturnCallback(fn (mixed $id): ?File => self::FILE_ID === $id ? $this->stored : null);

        return new NewOfficeDocument(
            new OfficeEditorConfig($editorOn ? 'https://office.example.com' : '', 'http://backend', '', 'https://app.example.com'),
            new DocumentRenderer(new XlsxRenderer(), new DocxRenderer(), new PptxRendererAdapter(new PptxRenderer($logger)), new FormulaProcess($logger)),
            $uploads,
            $files,
        );
    }

    private function user(): User
    {
        return $this->createStub(User::class);
    }
}
