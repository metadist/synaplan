<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Export;

use App\Service\Project\Export\ProjectExportSpool;
use App\Service\Project\Export\ProjectExportZip;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipStream\CompressionMethod;
use ZipStream\OperationMode;
use ZipStream\ZipStream;

/** What happens to the promised length when a file changes, the download stops, or there are very many files. */
final class ProjectExportAttackZipTest extends TestCase
{
    private const MEGABYTE = 1024 * 1024;
    /** G36. */
    private const MAX_GROWTH = 64 * self::MEGABYTE;
    private const COUNTED = 3000;

    private string $file;
    private ProjectExportSpool $spool;
    private ProjectExportZip $zip;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'project-export-attack');
        file_put_contents($this->file, str_repeat('a', self::COUNTED));
        $this->spool = new ProjectExportSpool();
        $this->zip = new ProjectExportZip();
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    /**
     * @return iterable<string, array{0: int|null}>
     */
    public static function changes(): iterable
    {
        yield 'it grew' => [self::COUNTED + 100];
        yield 'it shrank' => [self::COUNTED - 100];
        yield 'it was emptied' => [0];
        yield 'it is gone' => [null];
    }

    /**
     * @param int|null $bytes what the file holds when it is sent; null when it is gone
     */
    #[DataProvider('changes')]
    public function testAFileThatChangedSinceItWasCountedEndsTheDownloadWithAnError(?int $bytes): void
    {
        $this->spool->addFile('files/offer.docx', $this->file, self::COUNTED, 1);
        $this->spool->addText('project.json', '{}');
        $said = $this->zip->size($this->spool);
        null === $bytes ? unlink($this->file) : file_put_contents($this->file, str_repeat('b', $bytes));

        $sent = 0;
        $error = null;
        try {
            $this->zip->send($this->spool, static function (string $data) use (&$sent): void {
                $sent += \strlen($data);
            });
        } catch (\Throwable $e) {
            $error = $e;
        }

        self::assertNotNull($error, sprintf('%d of %d bytes were sent, so nobody learns that the file inside is cut.', $sent, $said));
        self::assertLessThan($said, $sent);
    }

    public function testNothingIsSentAfterTheDownloadWasStopped(): void
    {
        file_put_contents($this->file, str_repeat('a', 5 * self::MEGABYTE));
        $this->spool->addFile('files/film.mp4', $this->file, 5 * self::MEGABYTE, 1);
        $this->spool->addText('project.json', '{}');

        $pieces = 0;
        $error = null;
        try {
            $this->zip->send($this->spool, static function () use (&$pieces): void {
                if (3 === ++$pieces) {
                    throw new \RuntimeException('The download was stopped');
                }
            });
        } catch (\Throwable $e) {
            $error = $e;
        }

        self::assertStringContainsString('The download was stopped', (string) $error?->getMessage());
        self::assertSame(3, $pieces);
    }

    public function testCountingManyFilesHoldsNextToNothingInMemory(): void
    {
        for ($i = 0; $i < 30000; ++$i) {
            $this->spool->addFile('files/'.$i.'.pdf', $this->file, self::COUNTED, $i);
        }
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->zip->size($this->spool);

        $grew = memory_get_peak_usage() - $before;
        self::assertLessThan(self::MAX_GROWTH, $grew, sprintf('Counting 30000 files took %.0f MB.', $grew / self::MEGABYTE));
    }

    /**
     * @return iterable<string, array{0: list<int>}>
     */
    public static function sizes(): iterable
    {
        $most = 0xFFFFFFFF;
        yield 'nothing' => [[]];
        yield 'an empty file' => [[0]];
        yield 'as large as the old format can say' => [[$most, 1]];
        yield 'one byte more' => [[$most + 1, 1]];
        yield 'many files that are too much together' => [array_fill(0, 5, 1024 * self::MEGABYTE)];
        yield 'one file of 5 GB between small ones' => [[10, 5 * 1024 * self::MEGABYTE, 10]];
    }

    /**
     * The length is added up by hand. The library's own count is the measure.
     *
     * @param list<int> $sizes
     */
    #[DataProvider('sizes')]
    public function testTheLengthIsTheOneTheLibraryCounts(array $sizes): void
    {
        $library = new ZipStream(operationMode: OperationMode::SIMULATE_STRICT, defaultCompressionMethod: CompressionMethod::STORE, defaultEnableZeroHeader: false, sendHttpHeaders: false);
        foreach ($sizes as $i => $size) {
            $this->spool->addFile('files/Größe '.$i.'.mp4', $this->file, $size, $i);
            $library->addFileFromCallback(fileName: 'files/Größe '.$i.'.mp4', callback: static fn (): string => '', exactSize: $size);
        }

        self::assertSame($library->finish(), $this->zip->size($this->spool));
    }

    public function testMoreFilesThanTheOldFormatCanCount(): void
    {
        for ($i = 0; $i <= 0xFFFF; ++$i) {
            $this->spool->addText('files/'.$i.'.txt', '');
        }
        $said = $this->zip->size($this->spool);
        $target = fopen($this->file, 'w');
        self::assertIsResource($target);

        $this->zip->send($this->spool, static function (string $data) use ($target): void {
            fwrite($target, $data);
        });
        fclose($target);

        clearstatcache();
        self::assertSame($said, filesize($this->file));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->file, \ZipArchive::CHECKCONS));
        self::assertSame(0xFFFF + 1, $zip->numFiles);
        $zip->close();
    }
}
