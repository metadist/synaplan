<?php

declare(strict_types=1);

namespace App\Service\File;

use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The text a PDF already carries, page by page, read locally with poppler's
 * `pdftotext`. No network and no model: it tells which pages hold real text
 * and which are pictures before anything costly runs.
 */
final class PdfTextLayer implements ResetInterface
{
    private const TIMEOUT_SECONDS = 20;

    private const PAGE_BREAK = "\f";

    /** @var array{key: string, pages: list<string>|null}|null the last PDF read, so the gate and the reader share one run */
    private ?array $last = null;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $binary = 'pdftotext',
    ) {
    }

    /**
     * @return list<string>|null one entry per page, in order; null when the PDF could not be read
     */
    public function pages(string $absolutePdfPath): ?array
    {
        if (!is_file($absolutePdfPath) || 0 === filesize($absolutePdfPath)) {
            return null;
        }

        $key = $absolutePdfPath.'|'.filesize($absolutePdfPath).'|'.filemtime($absolutePdfPath);
        if (null !== $this->last && $this->last['key'] === $key) {
            return $this->last['pages'];
        }

        $pages = $this->run($absolutePdfPath);
        $this->last = ['key' => $key, 'pages' => $pages];

        return $pages;
    }

    public function reset(): void
    {
        $this->last = null;
    }

    /**
     * @return list<string>|null
     */
    private function run(string $absolutePdfPath): ?array
    {
        $process = new Process([$this->binary, '-enc', 'UTF-8', '-q', $absolutePdfPath, '-']);
        $process->setTimeout(self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (\Throwable $e) {
            $this->logger->info('PdfTextLayer: pdftotext did not run', ['error' => $e->getMessage()]);

            return null;
        }

        if (!$process->isSuccessful()) {
            $this->logger->info('PdfTextLayer: pdftotext refused the file', [
                'file' => basename($absolutePdfPath),
                'exit_code' => $process->getExitCode(),
            ]);

            return null;
        }

        $pages = explode(self::PAGE_BREAK, $process->getOutput());
        // pdftotext ends every page, the last one included, with a page break.
        if ('' === end($pages)) {
            array_pop($pages);
        }

        return [] === $pages ? null : array_map(trim(...), $pages);
    }
}
