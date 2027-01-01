<?php

namespace App\Tests\Service\File;

use App\Service\File\FileStorageService;
use App\Service\File\HeicConverter;
use App\Service\File\Index\IndexSpool;
use App\Service\File\Office\EditedFileMarks;
use App\Service\File\ThumbnailService;
use App\Service\File\UploadRefusal;
use App\Service\File\UserUploadPathBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class FileStorageServiceTest extends TestCase
{
    use HeicTestSupportTrait;

    private FileStorageService $service;
    private string $testUploadDir;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        // Create temp upload directory
        $this->testUploadDir = sys_get_temp_dir().'/synaplan_test_uploads_'.uniqid();
        mkdir($this->testUploadDir, 0755, true);

        $this->logger = $this->createMock(LoggerInterface::class);
        $thumbnailService = new ThumbnailService($this->testUploadDir, $this->logger);
        $this->service = new FileStorageService(
            $this->testUploadDir,
            $this->logger,
            new UserUploadPathBuilder(),
            $thumbnailService,
            new HeicConverter($this->logger)
        );
    }

    protected function tearDown(): void
    {
        // Clean up test directory
        if (is_dir($this->testUploadDir)) {
            $this->recursiveDelete($this->testUploadDir);
        }
    }

    public function testStoreUploadedFileSuccess(): void
    {
        // Create test file
        $testFile = $this->createTestFile('test.txt', 'Hello World');

        $uploadedFile = new UploadedFile(
            $testFile,
            'test.txt',
            'text/plain',
            null,
            true
        );

        $result = $this->service->storeUploadedFile($uploadedFile, 123);

        $this->assertTrue($result['success']);
        $this->assertNotEmpty($result['path']);
        $this->assertGreaterThan(0, $result['size']);
        $this->assertEquals('text/plain', $result['mime']);
        $this->assertNull($result['error']);

        // Verify file exists
        $this->assertTrue($this->service->fileExists($result['path']));
    }

    public function testDeletingAFileTakesTheTextStillToBeIndexedAlongEvenWithoutItsBinary(): void
    {
        file_put_contents($this->testUploadDir.'/plan.txt', 'binary');
        foreach (['plan.txt', 'not-kept.txt'] as $name) {
            foreach ([...IndexSpool::relativePaths($name), EditedFileMarks::relativePath($name)] as $rest) {
                file_put_contents($this->testUploadDir.'/'.$rest, 'text of the person');
            }
        }

        self::assertTrue($this->service->deleteFile('plan.txt'));
        self::assertFalse($this->service->deleteFile('not-kept.txt'));

        self::assertSame([], glob($this->testUploadDir.'/*'));
    }

    public function testStoreUploadedFileWithDisallowedExtension(): void
    {
        $testFile = $this->createTestFile('test.exe', 'binary data');

        $uploadedFile = new UploadedFile(
            $testFile,
            'test.exe',
            'application/x-msdownload',
            null,
            true
        );

        $result = $this->service->storeUploadedFile($uploadedFile, 123);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not allowed', $result['error']);
        $this->assertSame(UploadRefusal::TYPE, $result['code']);
    }

    public function testAnEmptyFileIsRefusedWithItsCode(): void
    {
        $uploadedFile = new UploadedFile($this->createTestFile('empty.txt', ''), 'empty.txt', 'text/plain', null, true);

        $result = $this->service->storeUploadedFile($uploadedFile, 123);

        $this->assertFalse($result['success']);
        $this->assertSame(UploadRefusal::EMPTY, $result['code']);
    }

    /** PHP keeps nothing of a file above its own limit: there is no body to measure, only the reason. */
    public function testAFileAboveTheLimitOfPhpIsTooLarge(): void
    {
        $result = $this->service->storeUploadedFile(new UploadedFile('', 'film.pdf', 'application/pdf', \UPLOAD_ERR_INI_SIZE), 123);

        $this->assertFalse($result['success']);
        $this->assertSame(UploadRefusal::TOO_LARGE, $result['code']);
    }

    public function testAnUploadThatBrokeOffNamesNoReasonThePersonCanChange(): void
    {
        $result = $this->service->storeUploadedFile(new UploadedFile('', 'film.pdf', 'application/pdf', \UPLOAD_ERR_PARTIAL), 123);

        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('code', $result);
    }

    /** What went wrong on the server can name a path: it is kept apart from the sentence every account reads. */
    public function testAFailureOnTheServerKeepsItsDetailOutOfTheSentence(): void
    {
        $uploadedFile = $this->getMockBuilder(UploadedFile::class)
            ->setConstructorArgs([$this->createTestFile('plan.txt', 'plan'), 'plan.txt', 'text/plain', null, true])
            ->onlyMethods(['getContent'])
            ->getMock();
        $uploadedFile->method('getContent')->willThrowException(new \RuntimeException('Failed to write file content to /srv/uploads/01/000/plan.txt'));

        $result = $this->service->storeUploadedFile($uploadedFile, 123);

        $this->assertFalse($result['success']);
        $this->assertSame('Failed to store file', $result['error']);
        $this->assertArrayNotHasKey('code', $result);
        $this->assertStringContainsString('/srv/uploads', $result['error_detail']);
    }

    public function testJarUploadsAreAllowedAndNeverExtracted(): void
    {
        $this->assertContains('jar', FileStorageService::getAllowedExtensions());
        $this->assertTrue(FileStorageService::skipsExtraction('jar'));
        $this->assertTrue(FileStorageService::skipsExtraction('JAR'));
        $this->assertFalse(FileStorageService::skipsExtraction('pdf'));

        $testFile = $this->createTestFile('mod.jar', "PK\x03\x04store-only");
        $uploadedFile = new UploadedFile(
            $testFile,
            'mod.jar',
            'application/java-archive',
            null,
            true
        );

        $result = $this->service->storeUploadedFile($uploadedFile, 123);

        $this->assertTrue($result['success']);
        $this->assertNull($result['error']);
        $this->assertTrue($this->service->fileExists($result['path']));
    }

    public function testStoreUploadedFileWithLargeSize(): void
    {
        // Create a file that reports as larger than allowed
        $testFile = $this->createTestFile('large.pdf', 'test');

        // Mock the UploadedFile to report a large size
        $uploadedFile = $this->getMockBuilder(UploadedFile::class)
            ->setConstructorArgs([$testFile, 'large.pdf', 'application/pdf', null, true])
            ->onlyMethods(['getSize'])
            ->getMock();

        $uploadedFile->method('getSize')->willReturn(150 * 1024 * 1024); // 150 MB

        $result = $this->service->storeUploadedFile($uploadedFile, 123);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('too large', $result['error']);
        $this->assertSame(UploadRefusal::TOO_LARGE, $result['code']);
    }

    public function testStoreUploadedFileTranscodesHeicToJpeg(): void
    {
        // Build a real HEIC sample so the store path exercises a true transcode.
        // Skip when the environment cannot genuinely encode/decode HEIC (e.g.
        // CI runners whose imagick lists HEIC but lacks a working libheif).
        $heicBytes = $this->createHeicSampleOrSkip(64, 64);
        $this->skipUnlessEnvironmentDecodesHeic($heicBytes);

        $testFile = tempnam(sys_get_temp_dir(), 'synaplan_test_');
        file_put_contents($testFile, $heicBytes);

        $uploadedFile = new UploadedFile(
            $testFile,
            'IMG_1234.heic',
            'image/heic',
            null,
            true
        );

        $result = $this->service->storeUploadedFile($uploadedFile, 123);

        $this->assertTrue($result['success']);
        $this->assertStringEndsWith('.jpg', $result['path']);
        $this->assertEquals('image/jpeg', $result['mime']);
        $this->assertEquals('jpg', $result['extension']);
        $this->assertEquals('heic', $result['converted_from']);
        $this->assertEquals('IMG_1234.jpg', $result['display_name']);

        // Stored file is a real JPEG on disk.
        $this->assertTrue($this->service->fileExists($result['path']));
        $this->assertEquals('image/jpeg', mime_content_type($this->service->getAbsolutePath($result['path'])));
    }

    public function testAnSvgUploadedAsHeicIsRejected(): void
    {
        $testFile = tempnam(sys_get_temp_dir(), 'synaplan_test_');
        file_put_contents($testFile, '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">'
            .'<image width="8" height="8" xlink:href="'.__FILE__.'"/></svg>');

        $result = $this->service->storeUploadedFile(new UploadedFile($testFile, 'IMG_1234.heic', 'image/heic', null, true), 123);

        $this->assertFalse($result['success']);
        $this->assertSame('', $result['path']);
        $this->assertStringContainsString('is not one', $result['error']);
    }

    public function testFileExistsReturnsTrueForExistingFile(): void
    {
        $testFile = $this->createTestFile('exists.txt', 'content');

        $uploadedFile = new UploadedFile(
            $testFile,
            'exists.txt',
            'text/plain',
            null,
            true
        );

        $result = $this->service->storeUploadedFile($uploadedFile, 123);

        $this->assertTrue($this->service->fileExists($result['path']));
    }

    public function testFileExistsReturnsFalseForNonExistingFile(): void
    {
        $this->assertFalse($this->service->fileExists('nonexistent/file.txt'));
    }

    public function testDeleteFileSuccess(): void
    {
        $testFile = $this->createTestFile('delete.txt', 'to be deleted');

        $uploadedFile = new UploadedFile(
            $testFile,
            'delete.txt',
            'text/plain',
            null,
            true
        );

        $result = $this->service->storeUploadedFile($uploadedFile, 123);
        $path = $result['path'];

        $this->assertTrue($this->service->fileExists($path));

        $deleted = $this->service->deleteFile($path);

        $this->assertTrue($deleted);
        $this->assertFalse($this->service->fileExists($path));
    }

    public function testDeleteNonExistentFile(): void
    {
        $deleted = $this->service->deleteFile('nonexistent/file.txt');

        $this->assertFalse($deleted);
    }

    public function testGenerateStoragePathCreatesOrganizedStructure(): void
    {
        $testFile = $this->createTestFile('organized.pdf', 'content');

        $uploadedFile = new UploadedFile(
            $testFile,
            'organized.pdf',
            'application/pdf',
            null,
            true
        );

        $result = $this->service->storeUploadedFile($uploadedFile, 456);
        $path = $result['path'];

        // Path should contain: {last2}/{prev3}/{paddedUserId}/year/month/filename
        $this->assertStringContainsString('56/004/00456/', $path);
        $this->assertStringContainsString(date('Y').'/', $path);
        $this->assertStringContainsString(date('m').'/', $path);
    }

    public function testStoreRawContentDoesNotCollideOnSameNameInTheSameSecond(): void
    {
        $first = $this->service->storeRawContent('one', 123, 'notes.txt', 'text/plain');
        $second = $this->service->storeRawContent('two', 123, 'notes.txt', 'text/plain');

        $this->assertTrue($first['success']);
        $this->assertTrue($second['success']);
        $this->assertNotSame($first['path'], $second['path']);
        $this->assertTrue($this->service->fileExists($first['path']));
        $this->assertTrue($this->service->fileExists($second['path']));
    }

    // Helper methods

    private function createTestFile(string $filename, string $content): string
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'synaplan_test_');
        file_put_contents($tempFile, $content);

        return $tempFile;
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);

        foreach ($files as $file) {
            $path = $dir.'/'.$file;
            is_dir($path) ? $this->recursiveDelete($path) : unlink($path);
        }

        rmdir($dir);
    }
}
