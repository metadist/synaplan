<?php

declare(strict_types=1);

namespace App\Tests\Unit\Plug\Extraction;

use App\Plug\Extraction\ExtractionQualityGate;
use App\Plug\Extraction\ExtractionRequest;
use App\Plug\Extraction\ExtractionResult;
use App\Plug\Extraction\ExtractionSense;
use App\Plug\PlugConfigService;
use App\Service\File\PdfTextLayer;
use App\Service\File\TextCleaner;
use PHPUnit\Framework\TestCase;

final class ExtractionQualityGateTest extends TestCase
{
    public function testEmptyResultFails(): void
    {
        $verdict = $this->gate()->verdict(
            ExtractionResult::of('', 'tika'),
            $this->pdfRequest(),
        );

        self::assertFalse($verdict->passed);
        self::assertSame('empty', $verdict->reason);
    }

    public function testNonPdfFamilyIsNotApplicable(): void
    {
        $text = 'Short but fine for a markdown file.';
        $verdict = $this->gate()->verdict(
            ExtractionResult::of($text, 'native'),
            new ExtractionRequest('/tmp/a.md', 'a.md', 'text/markdown', 'md', 1, false, 'text'),
        );

        self::assertTrue($verdict->passed);
        self::assertSame('not_applicable', $verdict->reason);
    }

    public function testPdfVerdictMatchesTextCleanerIsLowQuality(): void
    {
        $cleaner = new TextCleaner();
        $gate = $this->gate($cleaner);

        $good = 'The quarterly revenue for EMEA was 4.2 million EUR in Q3 2025.';
        $bad = 'aaaaaaa';

        self::assertFalse($cleaner->isLowQuality($good, 10, 3.0));
        self::assertTrue($cleaner->isLowQuality($bad, 10, 3.0));

        $goodVerdict = $gate->verdict(ExtractionResult::of($good, 'tika'), $this->pdfRequest());
        $badVerdict = $gate->verdict(ExtractionResult::of($bad, 'tika'), $this->pdfRequest());

        self::assertTrue($goodVerdict->passed);
        self::assertSame('quality_ok', $goodVerdict->reason);
        self::assertFalse($badVerdict->passed);
        self::assertSame('low_quality', $badVerdict->reason);
    }

    public function testMarkdownTablePassesEvenWhenEntropyIsLow(): void
    {
        $markdown = "# Report\n\n| A | A | A |\n| --- | --- | --- |\n| A | A | A |\n";
        $verdict = $this->gate()->verdict(
            ExtractionResult::of('AAAAAAA', 'docling', [], $markdown),
            $this->pdfRequest(),
        );

        self::assertTrue($verdict->passed);
        self::assertSame('markdown_structure', $verdict->reason);
    }

    /**
     * The reported PDF: Tika returns the footer of every page and nothing of
     * the pictures above it. Length and entropy are fine; the pages are empty.
     */
    public function testFootersOfAPicturePdfAreThinAndStillUsable(): void
    {
        $pages = array_map(static fn (int $n): string => 'Confidential - ACME GmbH - '.$n, range(1, 40));
        $layer = $this->createStub(PdfTextLayer::class);
        $layer->method('pages')->willReturn($pages);

        $verdict = $this->senseGate($layer)->verdict(
            ExtractionResult::of(implode("\n\n", $pages), 'tika'),
            $this->pdfRequest(),
        );

        self::assertFalse($verdict->passed);
        self::assertSame('thin', $verdict->reason);
        self::assertTrue($verdict->usable);
        self::assertSame(40, $verdict->units);
        self::assertSame(40, $verdict->unread);
        self::assertSame(
            ['passed' => false, 'reason' => 'thin', 'usable' => true, 'substance' => $verdict->substance, 'units' => 40, 'unread' => 40],
            $verdict->toArray(),
        );
    }

    /**
     * A passing read says what it measured. The chain needs the page count
     * to tell a step that counted pages from one that could not.
     */
    public function testATextPdfPassesAndCarriesItsPageCount(): void
    {
        $page = 'The quarterly revenue for EMEA was 4.2 million EUR in Q3 2025, up from 3.9 million.';
        $layer = $this->createStub(PdfTextLayer::class);
        $layer->method('pages')->willReturn([$page, $page, $page]);

        $verdict = $this->senseGate($layer)->verdict(
            ExtractionResult::of(implode("\n\n", [$page, $page, $page]), 'tika'),
            $this->pdfRequest(),
        );

        self::assertTrue($verdict->passed);
        self::assertSame('quality_ok', $verdict->reason);
        self::assertSame(
            ['passed' => true, 'reason' => 'quality_ok', 'substance' => 192, 'units' => 3, 'unread' => 0],
            $verdict->toArray(),
        );
    }

    /**
     * Tika reads a deck as one flat text. Nothing in it says how many
     * slides there are, so the verdict passes without a count.
     */
    public function testAFlatDeckTextPassesWithoutASlideCount(): void
    {
        $verdict = $this->senseGate()->verdict(
            ExtractionResult::of('Market size is EUR 36 million by 2028, with three competitors in the segment.', 'tika'),
            new ExtractionRequest('/tmp/plan.pptx', 'plan.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'pptx', 1, false, 'document'),
        );

        self::assertTrue($verdict->passed);
        self::assertNull($verdict->units);
        self::assertGreaterThan(0, $verdict->substance);
    }

    /**
     * An OCR or layout model reads what the text layer does not have. Its
     * result is judged by its own text, not by the empty pages of the layer.
     */
    public function testAResultRicherThanTheTextLayerIsJudgedByItsOwnText(): void
    {
        $layer = $this->createStub(PdfTextLayer::class);
        $layer->method('pages')->willReturn(['', '', '']);
        $ocr = str_repeat('The scanned contract names both parties and a term of 24 months. ', 6);

        $verdict = $this->senseGate($layer)->verdict(ExtractionResult::of($ocr, 'docling'), $this->pdfRequest());

        self::assertTrue($verdict->passed);
    }

    public function testAStepThatCountedItsPagesIsTakenAtItsWord(): void
    {
        $text = 'Ten pages of real text were read by the vision model, the rest was not looked at.';
        $gate = $this->senseGate($this->createStub(PdfTextLayer::class));

        $partial = $gate->verdict(
            ExtractionResult::of($text, 'rasterize_vision', ['pages_total' => 40, 'pages_read' => 10]),
            $this->pdfRequest(),
        );
        $complete = $gate->verdict(
            ExtractionResult::of('Invoice 4711 paid', 'rasterize_vision', ['pages_total' => 3, 'pages_read' => 3]),
            $this->pdfRequest(),
        );

        self::assertSame('thin', $partial->reason);
        self::assertSame(40, $partial->units);
        self::assertSame(30, $partial->unread);
        self::assertTrue($complete->passed);
    }

    public function testADeckOfEmptySlideHeadingsFailsAsEmpty(): void
    {
        $text = implode("\n\n", array_map(static fn (int $n): string => '## Slide '.$n.' — Untitled', range(1, 40)));

        $verdict = $this->senseGate()->verdict(
            ExtractionResult::of($text, 'structured_office'),
            new ExtractionRequest('/tmp/plan.pptx', 'plan.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'pptx', 1, false, 'document'),
        );

        self::assertFalse($verdict->passed);
        self::assertSame('empty', $verdict->reason);
        self::assertFalse($verdict->usable);
    }

    public function testUnreadableGlyphsFailAndAreNotUsable(): void
    {
        $verdict = $this->senseGate()->verdict(
            ExtractionResult::of(str_repeat('(cid:12)(cid:45)(cid:3) ', 40), 'tika'),
            $this->pdfRequest(),
        );

        self::assertFalse($verdict->passed);
        self::assertSame('unreadable', $verdict->reason);
        self::assertFalse($verdict->usable);
    }

    /**
     * A sheet of numbers repeats itself and has no pages. Judging it like a
     * paged document would send every spreadsheet to a vision model.
     */
    public function testSpreadsheetsAndPlainTextAreNotJudgedAsPagedDocuments(): void
    {
        $gate = $this->senseGate();
        $sheet = $gate->verdict(
            ExtractionResult::of("## Sheet\n\n| 1 | 2 |", 'structured_office'),
            new ExtractionRequest('/tmp/a.xlsx', 'a.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx', 1, false, 'document'),
        );
        $note = $gate->verdict(
            ExtractionResult::of('ok', 'native'),
            new ExtractionRequest('/tmp/a.md', 'a.md', 'text/markdown', 'md', 1, false, 'text'),
        );

        self::assertSame('not_applicable', $sheet->reason);
        self::assertSame('not_applicable', $note->reason);
    }

    /**
     * A deck of pictures has no text to keep, and the gate still reports
     * how many slides it counted.
     */
    public function testAnEmptyDeckFailsAndReportsItsSlideCount(): void
    {
        $verdict = $this->senseGate()->verdict(
            ExtractionResult::of("## Slide 1 — Untitled\n\n## Slide 2 — Untitled\n\n## Slide 3 — Untitled", 'structured_office'),
            new ExtractionRequest('/tmp/plan.pptx', 'plan.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'pptx', 1, false, 'document'),
        );

        self::assertFalse($verdict->passed);
        self::assertFalse($verdict->usable);
        self::assertSame('empty', $verdict->reason);
        self::assertSame(3, $verdict->units);
        self::assertSame(3, $verdict->unread);
    }

    /**
     * The reader stopped at its page cap and could not learn the page
     * count. What it read is kept as a partial read, never as the whole.
     */
    public function testAReadThatStoppedAtThePageCapIsNotTakenForTheWhole(): void
    {
        $verdict = $this->senseGate()->verdict(
            ExtractionResult::of('Invoice 4711 was paid on 3 March 2026 by bank transfer.', 'rasterize_vision', ['pages_incomplete' => true]),
            $this->pdfRequest(),
        );

        self::assertFalse($verdict->passed);
        self::assertTrue($verdict->usable);
        self::assertSame('thin', $verdict->reason);
        self::assertNull($verdict->units);
    }

    private function senseGate(?PdfTextLayer $layer = null): ExtractionQualityGate
    {
        $config = $this->createStub(PlugConfigService::class);
        $config->method('qualityApplyTo')->willReturn(['pdf']);
        $config->method('qualityMinLength')->willReturn(10);
        $config->method('qualityMinEntropy')->willReturn(3.0);

        return new ExtractionQualityGate($config, new TextCleaner(), new ExtractionSense(), $layer);
    }

    private function gate(?TextCleaner $cleaner = null): ExtractionQualityGate
    {
        $config = $this->createMock(PlugConfigService::class);
        $config->method('qualityApplyTo')->willReturn(['pdf']);
        $config->method('qualityMinLength')->willReturn(10);
        $config->method('qualityMinEntropy')->willReturn(3.0);

        return new ExtractionQualityGate($config, $cleaner ?? new TextCleaner());
    }

    private function pdfRequest(): ExtractionRequest
    {
        return new ExtractionRequest('/tmp/a.pdf', 'a.pdf', 'application/pdf', 'pdf', 1, false, 'document');
    }
}
