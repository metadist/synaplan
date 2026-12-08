<?php

declare(strict_types=1);

namespace App\Plug\Extraction;

use App\Plug\PlugConfigService;
use App\Service\File\PdfTextLayer;
use App\Service\File\TextCleaner;

/**
 * Decides whether an extracted text is good enough to stop the chain.
 *
 * Two checks. The configured one (EXTRACTION.QUALITY.apply_to, seeded `pdf`)
 * asks for min_length / min_entropy; a markdown result with a table or
 * heading still passes it (table-heavy pages are legitimately repetitive).
 * The sense check then asks what a reader would ask of a paged document:
 * do the pages and slides have text on them, and is it text at all
 * ({@see ExtractionSense}). A read that leaves most of the document out
 * fails as `thin` and stays usable.
 */
final readonly class ExtractionQualityGate
{
    /** Paged documents: a page or slide without text is a page nobody read. */
    private const SENSE_EXTENSIONS = ['pdf', 'doc', 'docx', 'odt', 'rtf', 'pages', 'ppt', 'pptx', 'odp', 'key'];

    /** A result with this many times the text of the PDF's own text layer was read another way (OCR, layout model). */
    private const BEYOND_TEXT_LAYER_FACTOR = 2;

    public function __construct(
        private PlugConfigService $plugConfig,
        private TextCleaner $textCleaner,
        private ?ExtractionSense $sense = null,
        private ?PdfTextLayer $textLayer = null,
    ) {
    }

    public function verdict(ExtractionResult $result, ExtractionRequest $request): GateVerdict
    {
        if ('' === trim($result->text) && (null === $result->markdown || '' === trim($result->markdown))) {
            return GateVerdict::fail('empty');
        }

        $text = '' !== trim($result->text) ? $result->text : (string) $result->markdown;
        $configured = $this->configuredVerdict($result, $request, $text);
        if (!$configured->passed || null === $this->sense || !$this->isPagedDocument($request)) {
            return $configured;
        }

        return $this->senseVerdict($this->sense, $configured, $result, $request, $text);
    }

    private function configuredVerdict(ExtractionResult $result, ExtractionRequest $request, string $text): GateVerdict
    {
        if (!$this->appliesTo($request)) {
            return GateVerdict::pass('not_applicable');
        }

        $lowQuality = $this->textCleaner->isLowQuality(
            $text,
            $this->plugConfig->qualityMinLength(),
            $this->plugConfig->qualityMinEntropy(),
        );
        if (!$lowQuality) {
            return GateVerdict::pass('quality_ok');
        }

        $markdown = $result->markdown ?? '';
        if ('' !== $markdown && $this->hasTableOrHeading($markdown)) {
            return GateVerdict::pass('markdown_structure');
        }

        return GateVerdict::fail('low_quality');
    }

    /**
     * The configured verdict stands when the text makes sense, and then
     * carries what was measured.
     */
    private function senseVerdict(
        ExtractionSense $check,
        GateVerdict $configured,
        ExtractionResult $result,
        ExtractionRequest $request,
        string $text,
    ): GateVerdict {
        $sense = $check->assess($text, $this->units($result, $request, $text), $this->sourceBytes($request));
        if (SenseVerdict::EMPTY === $sense->state || SenseVerdict::UNREADABLE === $sense->state) {
            return GateVerdict::fail($sense->state)->withCoverage($sense->substance, $sense->units, $sense->unread);
        }
        // The reader stopped at its page cap and could not learn how many
        // pages there are: what it read is real, and it may not be all.
        if (true === ($result->meta['pages_capped'] ?? false)) {
            return GateVerdict::thin($sense->substance);
        }

        // A step that looked at the pages itself knows what it read: its count
        // beats an estimate from the text.
        $total = $result->meta['pages_total'] ?? null;
        $read = $result->meta['pages_read'] ?? null;
        if (\is_int($total) && \is_int($read) && $total > 0) {
            return $read < $total
                ? GateVerdict::thin($sense->substance, $total, $total - $read)
                : $configured->withCoverage($sense->substance, $total, 0);
        }

        return SenseVerdict::THIN === $sense->state
            ? GateVerdict::thin($sense->substance, $sense->units, $sense->unread)
            : $configured->withCoverage($sense->substance, $sense->units, $sense->unread);
    }

    /**
     * The text of each page, when it can be known. A PDF result that says no
     * more than the PDF's own text layer is that text layer, so the layer's
     * pages are its pages.
     *
     * @return list<string>|null
     */
    private function units(ExtractionResult $result, ExtractionRequest $request, string $text): ?array
    {
        if (null !== $result->pages) {
            return $result->pages;
        }
        if (null === $this->textLayer || !$this->isPdf($request)) {
            return null;
        }

        $layer = $this->textLayer->pages($request->absolutePath);
        if (null === $layer || \count($layer) < 2) {
            return null;
        }

        $layerSubstance = ExtractionSense::substance(implode("\n", $layer));

        return ExtractionSense::substance($text) > self::BEYOND_TEXT_LAYER_FACTOR * $layerSubstance ? null : $layer;
    }

    private function sourceBytes(ExtractionRequest $request): ?int
    {
        $bytes = is_file($request->absolutePath) ? filesize($request->absolutePath) : false;

        return false === $bytes ? null : $bytes;
    }

    private function isPagedDocument(ExtractionRequest $request): bool
    {
        return 'document' === $request->family
            && (\in_array(strtolower($request->ext), self::SENSE_EXTENSIONS, true) || $this->isPdf($request));
    }

    private function isPdf(ExtractionRequest $request): bool
    {
        return 'pdf' === strtolower($request->ext) || str_contains(strtolower($request->mime), 'pdf');
    }

    private function appliesTo(ExtractionRequest $request): bool
    {
        $ext = strtolower($request->ext);
        $mime = strtolower($request->mime);
        foreach ($this->plugConfig->qualityApplyTo() as $token) {
            if ($token === $ext || $token === $request->family) {
                return true;
            }
            if ('pdf' === $token && ('pdf' === $ext || str_contains($mime, 'pdf'))) {
                return true;
            }
        }

        return false;
    }

    private function hasTableOrHeading(string $markdown): bool
    {
        foreach (preg_split("/\r\n|\n|\r/", $markdown) ?: [] as $line) {
            $trim = ltrim($line);
            if (str_starts_with($trim, '|')) {
                return true;
            }
            if (1 === preg_match('/^#{1,6}\s+\S/', $trim)) {
                return true;
            }
        }

        return false;
    }
}
