<?php

namespace App\Service\File;

use Psr\Log\LoggerInterface;

/**
 * PDF Rasterizer Service.
 *
 * Converts PDF pages to PNG images. Imagick is used only when the PDF coder
 * is actually permitted; the shipped ImageMagick policy sets
 * `rights="none"` for PDF, so we skip that engine after a one-time probe
 * and go straight to pdftoppm (issue #1794).
 */
final class PdfRasterizer
{
    private static ?bool $cachedImagickPdfAllowed = null;

    private static int $imagickPdfProbeCalls = 0;

    private string $lastEngine = '';
    private int $lastDpi = 0;
    private int $lastPages = 0;
    private bool $lastRunCut = false;

    /**
     * @param bool|null $imagickPdfAllowed When non-null, skip the process-wide
     *                                     policy probe (tests). Null = detect.
     */
    public function __construct(
        private LoggerInterface $logger,
        private string $uploadDir,
        private int $rasterizeDpi,
        private int $rasterizePageCap,
        private int $rasterizeTimeoutMs,
        private ?bool $imagickPdfAllowed = null,
    ) {
    }

    /**
     * Reset the process-wide Imagick-PDF probe. Tests only.
     */
    public static function resetImagickPdfProbeForTests(): void
    {
        self::$cachedImagickPdfAllowed = null;
        self::$imagickPdfProbeCalls = 0;
    }

    /**
     * How many times this process ran the Imagick-PDF probe. Tests only.
     */
    public static function imagickPdfProbeCallCountForTests(): int
    {
        return self::$imagickPdfProbeCalls;
    }

    /**
     * Whether this process will attempt Imagick for PDF reads.
     */
    public function willAttemptImagick(): bool
    {
        return $this->imagickCanReadPdf();
    }

    /**
     * Convert PDF pages to PNG images.
     *
     * @param string   $absolutePdfPath Absolute path to the PDF file
     * @param int|null $pageCap         Override the configured page cap (e.g. 1 for a poster)
     *
     * @return list<string> Absolute paths to the generated PNG files, in page order
     */
    public function pdfToPng(string $absolutePdfPath, ?int $pageCap = null): array
    {
        $cap = max(1, $pageCap ?? $this->rasterizePageCap);
        $this->lastRunCut = false;

        return array_values($this->rasterize($absolutePdfPath, 1, $cap));
    }

    /**
     * Convert the named pages only, so a caller that knows which pages need a
     * picture does not pay for the rest.
     *
     * @param list<int> $pages 1-based page numbers
     *
     * @return array<int, string> page number => absolute PNG path
     */
    public function pagesToPng(string $absolutePdfPath, array $pages): array
    {
        // One time limit for the whole request. Ten scattered pages are ten
        // rasterizer calls, and each used to get the full limit for itself.
        $deadline = hrtime(true) + $this->rasterizeTimeoutMs * 1_000_000;
        $this->lastRunCut = false;
        $images = [];
        foreach (self::ranges($pages) as $index => [$first, $last]) {
            $remainingMs = (int) (($deadline - hrtime(true)) / 1_000_000);
            if ($index > 0 && $remainingMs <= 0) {
                $this->logger->warning('Rasterizer: time limit reached, remaining pages skipped', [
                    'pages_done' => \count($images),
                    'first_page_skipped' => $first,
                ]);
                $this->lastRunCut = true;
                break;
            }
            $images += $this->rasterize($absolutePdfPath, $first, $last, max(1, $remainingMs));
        }
        ksort($images);

        return $images;
    }

    public function pageCap(): int
    {
        return max(1, $this->rasterizePageCap);
    }

    /**
     * Consecutive page numbers folded into [first, last] ranges, one
     * rasterizer call each.
     *
     * @param list<int> $pages
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function ranges(array $pages): array
    {
        $pages = array_values(array_unique(array_filter($pages, static fn (int $page): bool => $page >= 1)));
        sort($pages);

        $ranges = [];
        foreach ($pages as $page) {
            $last = array_key_last($ranges);
            if (null !== $last && $ranges[$last][1] === $page - 1) {
                $ranges[$last][1] = $page;
                continue;
            }
            $ranges[] = [$page, $page];
        }

        return $ranges;
    }

    /**
     * @param int|null $timeoutMs time this call may take; the configured limit when null
     *
     * @return array<int, string> page number => absolute PNG path
     */
    private function rasterize(string $absolutePdfPath, int $firstPage, int $lastPage, ?int $timeoutMs = null): array
    {
        if (!is_file($absolutePdfPath) || 0 === filesize($absolutePdfPath)) {
            $this->logger->warning('Rasterizer: PDF file missing or empty', ['file' => $absolutePdfPath]);

            return [];
        }

        $targetDir = $this->resolveTargetDir($absolutePdfPath);
        // A prefix of its own per call: two reads of the same PDF never share
        // page files, and every file this call wrote can be found again.
        $prefix = $targetDir.'/'.pathinfo($absolutePdfPath, PATHINFO_FILENAME).'-'.bin2hex(random_bytes(4));

        // Imagick only when the PDF coder is permitted. The shipped policy
        // denies it; probing once avoids a warning on every scanned PDF.
        if ($this->imagickCanReadPdf()) {
            $images = $this->pdfToPngViaImagick($absolutePdfPath, $prefix, $firstPage, $lastPage);
            if ([] !== $images) {
                return $images;
            }
        }

        $images = $this->pdfToPngViaPdftoppm($absolutePdfPath, $prefix, $firstPage, $lastPage, $timeoutMs ?? $this->rasterizeTimeoutMs);

        if ([] !== $images) {
            $this->lastEngine = 'pdftoppm';
            $this->lastDpi = $this->rasterizeDpi;
            $this->lastPages = count($images);

            $this->logger->info('Rasterizer success with pdftoppm', [
                'engine' => 'pdftoppm',
                'pages' => $this->lastPages,
                'dpi' => $this->lastDpi,
            ]);
        }

        return $images;
    }

    private function imagickCanReadPdf(): bool
    {
        if (null !== $this->imagickPdfAllowed) {
            return $this->imagickPdfAllowed;
        }

        if (null !== self::$cachedImagickPdfAllowed) {
            return self::$cachedImagickPdfAllowed;
        }

        self::$cachedImagickPdfAllowed = $this->probeImagickPdfPolicy();

        return self::$cachedImagickPdfAllowed;
    }

    private function probeImagickPdfPolicy(): bool
    {
        ++self::$imagickPdfProbeCalls;

        if (!class_exists(\Imagick::class)) {
            return false;
        }

        if (\is_callable([\Imagick::class, 'getPolicy'])) {
            try {
                $rights = strtolower(trim((string) \Imagick::getPolicy('coder', 'PDF')));
                if ('none' === $rights) {
                    $this->logger->info('Rasterizer: skipping Imagick for PDF (coder policy is none)');

                    return false;
                }
                if ('' !== $rights) {
                    // Coder is explicitly permitted. Do not let a probe blob
                    // override that and disable Imagick for the whole process.
                    return true;
                }
            } catch (\Throwable) {
                // Policy query unsupported or unset — fall through to a blob probe.
            }
        }

        try {
            $imagick = new \Imagick();
            $imagick->setResolution(2, 2);
            $imagick->readImageBlob(self::minimalValidPdf());
            $imagick->clear();
            $imagick->destroy();

            return true;
        } catch (\Throwable $e) {
            $this->logger->info('Rasterizer: skipping Imagick for PDF', [
                'reason' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * One-page 3×3 PDF with a real xref/startxref so a policy-allowed Imagick
     * does not reject the probe as malformed and cache "cannot read PDF".
     */
    private static function minimalValidPdf(): string
    {
        $objects = [
            '1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj',
            '2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj',
            '3 0 obj<</Type/Page/MediaBox[0 0 3 3]/Parent 2 0 R>>endobj',
        ];

        $body = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $object) {
            $offsets[] = strlen($body);
            $body .= $object."\n";
        }

        $xrefPos = strlen($body);
        $xref = "xref\n0 4\n".sprintf("%010d 65535 f \n", 0);
        foreach ([1, 2, 3] as $id) {
            $xref .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        return $body.$xref."trailer<</Size 4/Root 1 0 R>>\nstartxref\n".$xrefPos."\n%%EOF\n";
    }

    /**
     * @return array<int, string> page number => absolute PNG path
     */
    private function pdfToPngViaImagick(string $absolutePdfPath, string $prefix, int $firstPage, int $lastPage): array
    {
        try {
            $imagick = new \Imagick();
            $imagick->setResolution($this->rasterizeDpi, $this->rasterizeDpi);
            // The explicit coder keeps a non-PDF file with a .pdf name away from other coders.
            $imagick->readImage('pdf:'.$absolutePdfPath);
            $lastPage = min($lastPage, $imagick->getNumberImages());

            $images = [];
            for ($page = $firstPage; $page <= $lastPage; ++$page) {
                $imagick->setIteratorIndex($page - 1);
                $imagick->setImageFormat('png');
                $outputPath = $prefix.'-'.$page.'.png';

                if ($imagick->writeImage($outputPath)) {
                    if (is_file($outputPath) && filesize($outputPath) > 0) {
                        $images[$page] = $outputPath;
                    } else {
                        $this->logger->warning('Rasterizer Imagick: write failed', ['output' => $outputPath]);
                    }
                }
            }

            $imagick->clear();
            $imagick->destroy();

            if ([] !== $images) {
                $this->lastEngine = 'imagick';
                $this->lastDpi = $this->rasterizeDpi;
                $this->lastPages = count($images);

                $this->logger->info('Rasterizer success with Imagick', [
                    'engine' => 'imagick',
                    'pages' => $this->lastPages,
                    'dpi' => $this->lastDpi,
                ]);
            }

            return $images;
        } catch (\Throwable $e) {
            $this->logger->warning('Rasterizer Imagick failed, falling back to pdftoppm', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Fallback method using pdftoppm command-line tool.
     *
     * @return array<int, string> page number => absolute PNG path
     */
    private function pdfToPngViaPdftoppm(string $absolutePdfPath, string $prefix, int $firstPage, int $lastPage, int $timeoutMs): array
    {
        $cmd = sprintf(
            'pdftoppm -png -r %d -f %d -l %d %s %s',
            $this->rasterizeDpi,
            $firstPage,
            $lastPage,
            escapeshellarg($absolutePdfPath),
            escapeshellarg($prefix)
        );

        $this->execWithTimeout($cmd, $timeoutMs);

        // Pages written before a timeout are kept: they are read.
        return self::writtenPages($prefix);
    }

    /**
     * The page files one pdftoppm call wrote. pdftoppm pads the page number
     * to the width of the document's page count (`-7`, `-07`, `-007`), so the
     * files are listed and their number read, never guessed from the name.
     *
     * @return array<int, string> page number => absolute PNG path
     */
    private static function writtenPages(string $prefix): array
    {
        $dir = dirname($prefix);
        $stem = basename($prefix).'-';
        $pages = [];

        foreach (scandir($dir) ?: [] as $entry) {
            if (!str_starts_with($entry, $stem) || !str_ends_with($entry, '.png')) {
                continue;
            }
            $number = substr($entry, strlen($stem), -4);
            $file = $dir.'/'.$entry;
            if (ctype_digit($number) && is_file($file) && filesize($file) > 0) {
                $pages[(int) $number] = $file;
            }
        }
        ksort($pages);

        return $pages;
    }

    /**
     * Execute command with timeout.
     */
    private function execWithTimeout(string $cmd, int $timeoutMs): void
    {
        $timeoutSec = max(1, (int) ceil($timeoutMs / 1000));
        $fullCmd = sprintf('timeout %ds %s 2>&1', $timeoutSec, $cmd);

        exec($fullCmd, $output, $returnCode);

        if (0 !== $returnCode) {
            $this->lastRunCut = true;
            $this->logger->error('Rasterizer exec failed', [
                'command' => $cmd,
                'return_code' => $returnCode,
                'output' => implode("\n", $output),
            ]);
        }
    }

    /**
     * Resolve target directory for PNG files.
     */
    private function resolveTargetDir(string $absolutePdfPath): string
    {
        $uploadBase = rtrim($this->uploadDir, '/').'/';

        // If PDF is in upload directory, write PNGs next to it
        if (str_starts_with($absolutePdfPath, $uploadBase)) {
            $dir = dirname($absolutePdfPath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }

            return $dir;
        }

        // Otherwise, use temp folder
        return $this->ensureTempDir();
    }

    /**
     * Ensure temp directory exists.
     */
    private function ensureTempDir(): string
    {
        $dir = rtrim($this->uploadDir, '/').'/tmp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        return $dir;
    }

    /**
     * Get last used engine (imagick or pdftoppm).
     */
    public function getLastEngine(): string
    {
        return $this->lastEngine;
    }

    /**
     * Whether the last call ended before it had rendered every page it was
     * asked for: the time limit ran out, or the renderer stopped with an
     * error. The pages it did write are returned all the same.
     */
    public function lastRunWasCut(): bool
    {
        return $this->lastRunCut;
    }

    /**
     * Get last used DPI.
     */
    public function getLastDpi(): int
    {
        return $this->lastDpi;
    }

    /**
     * Get last number of pages processed.
     */
    public function getLastPages(): int
    {
        return $this->lastPages;
    }
}
