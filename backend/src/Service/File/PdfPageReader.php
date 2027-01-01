<?php

declare(strict_types=1);

namespace App\Service\File;

use App\AI\Service\AiFacade;
use App\Plug\Extraction\ExtractionSense;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads a PDF page by page. A page that carries its own text is read from
 * the file, at no cost. Only a page that is a picture (a scan, a slide
 * exported as an image) is rasterized and shown to the vision model. One
 * with nothing on it is empty, and no model is asked. All are merged in page
 * order, and the result says how many pages were read.
 *
 * Vision is boxed in: at most the rasterizer's page cap, no new page once
 * {@see VISION_BUDGET_SECONDS} have passed, and none after the provider
 * failed twice in a row. Whatever was read by then is returned. A call that
 * is already running ends on the provider's own timeout.
 */
final readonly class PdfPageReader
{
    /** Seconds the vision model gets for one document. */
    public const VISION_BUDGET_SECONDS = 60;

    /** A provider that failed this often in a row is down; further pages only wait for the same error. */
    private const MAX_CONSECUTIVE_FAILURES = 2;

    private const OCR_PROMPT = 'Extract every piece of written text from this PDF page. '
        .'Return only the text exactly as it appears, preserving line breaks. '
        .'Do not provide any descriptions. '
        .'If no text is present, return an empty string.';

    private const DESCRIBE_PROMPT = 'Describe this PDF page so it can be found by search later. '
        .'Cover any voucher, receipt, form, stamp, logo, amounts, dates, names, '
        .'and other printed or handwritten marks. '
        .'If any text is legible, transcribe it after a line "Text on page:". '
        .'Be factual and concise.';

    public function __construct(
        private PdfRasterizer $rasterizer,
        private PdfTextLayer $textLayer,
        private AiFacade $aiFacade,
        private TextCleaner $textCleaner,
        private LoggerInterface $logger,
        private ClockInterface $clock,
        #[Autowire('%app.upload_dir%')]
        private string $uploadDir,
    ) {
    }

    /**
     * @param array<string, mixed> $baseMeta
     * @param bool                 $describe describe picture pages for search instead of transcribing them
     *
     * @return array{0: string, 1: array<string, mixed>} [text, meta]; meta carries `pages_total` and
     *                                                   `pages_read` when the page count is known
     */
    public function read(string $absolutePath, ?int $userId, array $baseMeta, bool $describe = false): array
    {
        $layer = $this->layerByPage($absolutePath);
        $total = null === $layer ? $this->textLayer->pageCount($absolutePath) : \count($layer);
        $readable = array_filter($layer ?? [], ExtractionSense::isRead(...));

        if (null !== $layer && \count($readable) === $total) {
            return $this->result($layer, [], 'pdf_text_layer', $total, $total, $baseMeta);
        }

        $images = $this->rasterize($absolutePath, $layer, $readable);
        if ([] === $images) {
            $this->logger->warning('PdfPageReader: PDF rasterization failed');

            return [] === $readable
                ? ['', ['strategy' => 'rasterize_failed'] + $baseMeta]
                : $this->result($layer ?? [], [], 'pdf_text_layer', $total, \count($readable), $baseMeta);
        }

        try {
            return $this->readWithVision($images, $layer ?? [], $readable, $total, $userId, $baseMeta, $describe);
        } finally {
            foreach ($images as $image) {
                if (is_file($image)) {
                    @unlink($image);
                }
            }
        }
    }

    /**
     * @param array<int, string>   $images   page => PNG
     * @param array<int, string>   $layer    page => text the PDF carries
     * @param array<int, string>   $readable the pages of `$layer` with real text
     * @param array<string, mixed> $baseMeta
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function readWithVision(array $images, array $layer, array $readable, ?int $total, ?int $userId, array $baseMeta, bool $describe): array
    {
        $deadline = $this->now() + self::VISION_BUDGET_SECONDS;
        $this->logger->info('PdfPageReader: reading picture pages with vision', [
            'pages' => \count($images),
            'pages_total' => $total,
        ]);

        [$seen, $providerDown] = $this->look($images, $userId, $describe, $deadline);
        if ([] === $seen) {
            // No page got an answer: the provider is down, has no key, or is
            // rate limited. A describe retry would only send every page again.
            $this->logger->warning('PdfPageReader: Vision AI answered no PDF page', ['pages' => \count($images)]);

            return [] === $readable
                ? ['', ['strategy' => 'vision_failed', 'pages' => \count($images)] + $baseMeta]
                : $this->result($layer, [], 'pdf_text_layer', $total, \count($readable), $baseMeta + ['vision_failed' => true]);
        }

        // A scanned voucher or photo page often gives an empty transcript
        // though the page is full of marks. When the document has no other
        // text, describe those pages so something searchable lands. Not
        // after the provider went down: it would only be asked again.
        if (!$describe && !$providerDown && [] === $readable && '' === trim(implode('', $seen))) {
            $this->logger->info('PdfPageReader: PDF OCR empty, retrying pages with describe prompt');
            [$described, $providerDown] = $this->look($images, $userId, true, $deadline);
            $seen = $described + $seen;
            $describe = true;
        }

        $read = \count($readable + $seen);
        $meta = ['pages' => \count($images), 'engine' => $this->rasterizer->getLastEngine()] + $baseMeta;
        // Without a page count nobody can tell that this is the whole
        // document once the read stopped early. The gate must not take it
        // for the whole.
        if (null === $total && $this->stoppedEarly($images, $seen)) {
            $meta['pages_incomplete'] = true;
        }
        if ('' === trim(implode('', $readable + $seen)) && ($providerDown || \count($seen) < \count($images) || $read < (int) $total || isset($meta['pages_incomplete']))) {
            // Nobody has seen every page, so nothing says that the file has no text.
            $meta[ReaderOutage::KEY] = true;
        }

        return $this->result(
            $layer,
            $seen,
            $describe ? 'rasterize_vision_describe' : 'rasterize_vision',
            $total,
            $read,
            $meta,
        );
    }

    /**
     * The document may go on past what was read: as many pictures as the
     * cap allows, a rendering that was cut off, or a rendered page that got
     * no answer from the vision model.
     *
     * @param array<int, string> $images
     * @param array<int, string> $seen
     */
    private function stoppedEarly(array $images, array $seen): bool
    {
        return \count($images) >= $this->rasterizer->pageCap()
            || $this->rasterizer->lastRunWasCut()
            || \count($seen) < \count($images);
    }

    /**
     * The PDF's own text keyed by page number, or null when it cannot be read.
     *
     * A page whose fonts carry no character map comes out as `(cid:12)` codes
     * or replacement marks. That is a page without text: it is emptied here,
     * so it goes to vision like a picture and its glyphs stay out of the result.
     *
     * @return array<int, string>|null
     */
    private function layerByPage(string $absolutePath): ?array
    {
        $pages = $this->textLayer->pages($absolutePath);
        if (null === $pages) {
            return null;
        }

        $pages = array_map(
            static fn (string $page): string => ExtractionSense::isUnreadable($page) ? '' : $page,
            $pages,
        );

        return array_combine(range(1, \count($pages)), $pages);
    }

    /**
     * Pictures of the pages that need a look: the ones without text of their
     * own, up to the page cap, and the empty ones before them. A PDF whose
     * text layer is unknown gets its first pages, as before.
     *
     * @param array<int, string>|null $layer
     * @param array<int, string>      $readable
     *
     * @return array<int, string> page => PNG
     */
    private function rasterize(string $absolutePath, ?array $layer, array $readable): array
    {
        if (null === $layer) {
            $images = $this->rasterizer->pdfToPng($absolutePath);

            return [] === $images ? [] : array_combine(range(1, \count($images)), $images);
        }

        $images = [];
        $deadline = $this->now() + self::VISION_BUDGET_SECONDS;
        foreach (array_chunk(array_keys(array_diff_key($layer, $readable)), $this->rasterizer->pageCap()) as $pages) {
            $rendered = $this->rasterizer->pagesToPng($absolutePath, $pages);
            $images += $rendered;
            // The cap is for the model. Empty pages need none, so what comes after them is not left out.
            if ([] === $rendered || $this->now() > $deadline || !array_all($rendered, BlankPage::is(...))) {
                break;
            }
        }

        return $images;
    }

    /**
     * Show the pages to the vision model, one by one.
     *
     * @param array<int, string> $images page => PNG
     *
     * @return array{0: array<int, string>, 1: bool} page => text for every page that got an answer (the text
     *                                               may be empty), and whether the provider failed often enough
     *                                               in a row to count as down
     */
    private function look(array $images, ?int $userId, bool $describe, float $deadline): array
    {
        $seen = [];
        $failures = 0;

        foreach ($images as $page => $image) {
            if (BlankPage::is($image)) {
                $seen[$page] = '';
                continue;
            }
            // Checked before every call, answered or not: a provider that
            // takes a minute to fail gets no second page and no describe pass.
            if ($this->now() > $deadline) {
                $this->logger->info('PdfPageReader: vision time budget used up', [
                    'pages_seen' => \count($seen),
                    'pages_left' => \count($images) - \count($seen),
                ]);
                break;
            }

            try {
                $result = $this->aiFacade->analyzeImage(
                    $this->relativeToUploads($image),
                    $describe ? self::DESCRIBE_PROMPT : self::OCR_PROMPT,
                    $userId,
                );
                $failures = 0;
                if ($result['answer_cut'] ?? false) {
                    // Not an empty page: the model never got to its text. The
                    // page stays unread, so the result says what is missing.
                    $this->logger->warning('PdfPageReader: the vision answer was cut off before the page text', ['page' => $page]);
                    continue;
                }
                $text = trim((string) ($result['content'] ?? ''));
                $seen[$page] = !$describe && VisionReplyText::saysNoText($text) ? '' : $text;
            } catch (\Throwable $e) {
                $this->logger->warning('PdfPageReader: Vision AI failed for page', [
                    'page' => $page,
                    'error' => $e->getMessage(),
                ]);
                if (++$failures >= self::MAX_CONSECUTIVE_FAILURES) {
                    break;
                }
            }
        }

        return [$seen, $failures >= self::MAX_CONSECUTIVE_FAILURES];
    }

    /**
     * Merge both sources in page order: what vision read on a page wins over
     * the scraps of text that page carried.
     *
     * @param array<int, string>   $layer
     * @param array<int, string>   $seen
     * @param array<string, mixed> $meta
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function result(array $layer, array $seen, string $strategy, ?int $total, ?int $read, array $meta): array
    {
        $pages = array_unique(array_merge(array_keys($layer), array_keys($seen)));
        sort($pages);

        $parts = [];
        foreach ($pages as $page) {
            $text = trim($seen[$page] ?? '');
            $text = '' !== $text ? $text : trim($layer[$page] ?? '');
            if ('' !== $text) {
                $parts[] = $text;
            }
        }
        $text = $this->textCleaner->clean(implode("\n\n", $parts));

        if ('' === trim($text)) {
            return ['', ['strategy' => $strategy] + $meta];
        }

        $this->logger->info('PdfPageReader: PDF read', [
            'strategy' => $strategy,
            'pages_total' => $total,
            'pages_read' => $read,
            'bytes' => \strlen($text),
        ]);

        // The pages read are known also when the total is not: the chain may
        // have the total from an earlier step.
        $coverage = null === $read ? [] : ['pages_read' => $read, 'pages_from_vision' => \count($seen)];
        if ([] !== $coverage && null !== $total) {
            $coverage = ['pages_total' => $total] + $coverage;
        }

        return [$text, ['strategy' => $strategy] + $coverage + $meta];
    }

    private function relativeToUploads(string $absolutePath): string
    {
        $uploadBase = rtrim($this->uploadDir, '/').'/';

        return str_starts_with($absolutePath, $uploadBase)
            ? substr($absolutePath, \strlen($uploadBase))
            : basename($absolutePath);
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
