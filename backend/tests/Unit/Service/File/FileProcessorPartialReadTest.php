<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\AI\Service\AiFacade;
use App\Plug\Extraction\ExtractionQualityGate;
use App\Plug\Extraction\ExtractionRegistry;
use App\Plug\Extraction\ExtractionSense;
use App\Plug\PlugConfigService;
use App\Service\File\FileProcessor;
use App\Service\File\HeicConverter;
use App\Service\File\Office\StructuredTextExtractor;
use App\Service\File\PdfRasterizer;
use App\Service\File\PdfTextLayer;
use App\Service\File\ReadingNote;
use App\Service\File\TextCleaner;
use App\Service\File\TikaClient;
use App\Service\File\VideoAnalysisService;
use App\Service\Stt\WhisperService;
use App\Tests\Support\PdfPageReaderFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A long, picture-heavy business plan came back as "nonsense": the chain
 * stopped at the first step that returned any text at all. A read that
 * leaves most of the document out is not a result; the chain goes on and,
 * when nothing reads the whole document, says what is missing.
 */
final class FileProcessorPartialReadTest extends TestCase
{
    private const FOOTERS = ['Confidential - ACME GmbH - 1', 'Confidential - ACME GmbH - 2', 'Confidential - ACME GmbH - 3'];

    private const PAGE = 'Revenue target for the year is EUR 125000, with 37 customers and a churn of 1.1 percent.';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/partial-read-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        copy(dirname(__DIR__, 3).'/Fixtures/extraction/files/tiny.pdf', $this->dir.'/plan.pdf');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testFootersAreNotTheResultWhenVisionCanReadThePages(): void
    {
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(3))->method('analyzeImage')->willReturn(['content' => self::PAGE]);

        [$text, $meta] = $this->processor($ai, pageCap: 10)->extractText('plan.pdf', 'pdf', 1);

        self::assertSame(implode("\n\n", [self::PAGE, self::PAGE, self::PAGE]), $text);
        self::assertSame('rasterize_vision', $meta['strategy']);
        self::assertSame(['tika' => 'thin', 'pdf_vision' => 'quality_ok'], $this->verdicts($meta));
        self::assertArrayNotHasKey('quality', $meta);
    }

    public function testAPartialVisionReadSaysHowMuchOfTheDocumentItCovers(): void
    {
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willReturn(['content' => self::PAGE]);

        [$text, $meta] = $this->processor($ai, pageCap: 1)->extractText('plan.pdf', 'pdf', 1);

        self::assertStringStartsWith(ReadingNote::partial(3, 2), $text);
        self::assertStringContainsString(self::PAGE, $text);
        self::assertSame('partial', $meta['quality']);
        self::assertSame(['unit' => 'page', 'total' => 3, 'unread' => 2], $meta['coverage']);
        self::assertSame('rasterize_vision', $meta['strategy']);
        self::assertSame(['tika' => 'thin', 'pdf_vision' => 'thin'], $this->verdicts($meta));
    }

    public function testWithoutAVisionModelTheFootersComeBackMarkedAsPartial(): void
    {
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willThrowException(new \RuntimeException('no vision model configured'));

        [$text, $meta] = $this->processor($ai, pageCap: 10)->extractText('plan.pdf', 'pdf', 1);

        self::assertStringStartsWith(ReadingNote::partial(3, 3), $text);
        self::assertStringContainsString('Confidential - ACME GmbH - 3', $text);
        self::assertSame('partial', $meta['quality']);
        self::assertSame('tika', $meta['strategy']);
    }

    /**
     * What the old deck reader returned: a heading per slide and nothing
     * under it. That is no text, so the next step gets its turn.
     */
    public function testADeckOfEmptySlideHeadingsIsNotAResult(): void
    {
        file_put_contents($this->dir.'/plan.pptx', "PK\x03\x04");
        $structured = $this->createStub(StructuredTextExtractor::class);
        $structured->method('supports')->willReturn(true);
        $structured->method('extract')->willReturn("## Slide 1 — Untitled\n\n## Slide 2 — Untitled\n\n## Slide 3 — Untitled");

        $everything = implode("\n\n", [self::PAGE, 'The second slide names the three markets the plan starts in.', 'The third slide lists the team and its open positions.']);
        $tika = $this->createStub(TikaClient::class);
        $tika->method('isEnabled')->willReturn(true);
        $tika->method('extractText')->willReturn([$everything, []]);

        [$text, $meta] = $this->processor($this->createStub(AiFacade::class), chain: ['structured_office', 'tika'], tika: $tika, structured: $structured)
            ->extractText('plan.pptx', 'pptx', 1);

        self::assertSame($everything, $text);
        self::assertSame('tika', $meta['strategy']);
        self::assertArrayNotHasKey('quality', $meta);
        self::assertSame(['structured_office' => 'empty', 'tika' => 'not_applicable'], $this->verdicts($meta));
    }

    /**
     * A deck of pictures. The deck reader finds no text and counts three
     * slides. Tika returns the footer of each slide as flat text, which
     * used to pass as the whole deck. It is kept, and marked as partial.
     */
    public function testFootersOfAPictureOnlyDeckDoNotPassAsTheWholeDeck(): void
    {
        file_put_contents($this->dir.'/plan.pptx', "PK\x03\x04");
        $structured = $this->createStub(StructuredTextExtractor::class);
        $structured->method('supports')->willReturn(true);
        $structured->method('extract')->willReturn(implode("\n\n", array_map(
            static fn (int $slide): string => '## Slide '.$slide." — Untitled\n\n".ReadingNote::PICTURE_ONLY_SLIDE,
            [1, 2, 3],
        )));

        [$text, $meta] = $this->processor($this->createStub(AiFacade::class), chain: ['structured_office', 'tika'], structured: $structured)
            ->extractText('plan.pptx', 'pptx', 1);

        self::assertStringStartsWith(ReadingNote::partial(3, 3, ReadingNote::UNIT_SLIDE), $text);
        self::assertStringContainsString('Confidential - ACME GmbH - 3', $text);
        self::assertSame('tika', $meta['strategy']);
        self::assertSame('partial', $meta['quality']);
        self::assertSame(['unit' => 'slide', 'total' => 3, 'unread' => 3], $meta['coverage']);
        self::assertSame(['structured_office' => 'empty', 'tika' => 'thin'], $this->verdicts($meta));
    }

    /**
     * A deck with text on one of three slides. The deck reader says so.
     * Tika then returns the same text without slide headings, which looks
     * complete. The result is still the partial read, with its note.
     */
    public function testAFlatTikaReadDoesNotHideThatMostSlidesAreUnread(): void
    {
        file_put_contents($this->dir.'/plan.pptx', "PK\x03\x04");
        $tika = $this->createStub(TikaClient::class);
        $tika->method('isEnabled')->willReturn(true);
        $tika->method('extractText')->willReturn([self::PAGE, []]);

        [$text, $meta] = $this->processor($this->createStub(AiFacade::class), chain: ['structured_office', 'tika'], tika: $tika, structured: $this->deckWithOneReadableSlide())
            ->extractText('plan.pptx', 'pptx', 1);

        self::assertStringStartsWith(ReadingNote::partial(3, 2, ReadingNote::UNIT_SLIDE), $text);
        self::assertStringContainsString('## Slide 1 — Plan', $text);
        self::assertSame('structured_office', $meta['strategy']);
        self::assertSame('partial', $meta['quality']);
        self::assertSame(['unit' => 'slide', 'total' => 3, 'unread' => 2], $meta['coverage']);
        self::assertSame(['structured_office' => 'thin', 'tika' => 'thin'], $this->verdicts($meta));
    }

    /**
     * The same deck, but the next step read the picture slides too and
     * brings far more text. That is a complete read and it wins.
     */
    public function testAStepThatReadsClearlyMoreThanTheDeckReaderWins(): void
    {
        file_put_contents($this->dir.'/plan.pptx', "PK\x03\x04");
        $everything = implode("\n\n", [self::PAGE, self::PAGE.' Second slide.', self::PAGE.' Third slide.']);
        $tika = $this->createStub(TikaClient::class);
        $tika->method('isEnabled')->willReturn(true);
        $tika->method('extractText')->willReturn([$everything, []]);

        [$text, $meta] = $this->processor($this->createStub(AiFacade::class), chain: ['structured_office', 'tika'], tika: $tika, structured: $this->deckWithOneReadableSlide())
            ->extractText('plan.pptx', 'pptx', 1);

        self::assertSame($everything, $text);
        self::assertSame('tika', $meta['strategy']);
        self::assertArrayNotHasKey('quality', $meta);
        self::assertSame(['structured_office' => 'thin', 'tika' => 'not_applicable'], $this->verdicts($meta));
    }

    public function testGlyphsNobodyCanReadAreNotStoredAsText(): void
    {
        $tika = $this->createStub(TikaClient::class);
        $tika->method('isEnabled')->willReturn(true);
        $tika->method('extractText')->willReturn([str_repeat('(cid:12)(cid:45)(cid:3) ', 60), []]);

        [$text, $meta] = $this->processor($this->createStub(AiFacade::class), chain: ['tika'], tika: $tika)->extractText('plan.pdf', 'pdf', 1);

        self::assertSame('', $text);
        self::assertSame('chain_exhausted', $meta['strategy']);
        self::assertSame(['tika' => 'unreadable'], $this->verdicts($meta));
    }

    /**
     * @param list<string> $chain
     */
    private function processor(
        AiFacade $ai,
        int $pageCap = 10,
        array $chain = ['tika', 'pdf_vision'],
        ?TikaClient $tika = null,
        ?StructuredTextExtractor $structured = null,
    ): FileProcessor {
        if (null === $tika) {
            $tika = $this->createStub(TikaClient::class);
            $tika->method('isEnabled')->willReturn(true);
            $tika->method('extractText')->willReturn([implode("\n\n", self::FOOTERS), []]);
        }

        $layer = $this->createStub(PdfTextLayer::class);
        $layer->method('pages')->willReturn(self::FOOTERS);

        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn($pageCap);
        $rasterizer->method('getLastEngine')->willReturn('pdftoppm');
        $rasterizer->method('pagesToPng')->willReturnCallback(function (string $pdf, array $pages): array {
            $images = [];
            foreach ($pages as $page) {
                $images[$page] = $this->dir.'/page-'.$page.'.png';
                file_put_contents($images[$page], 'png');
            }

            return $images;
        });

        $plugConfig = $this->createStub(PlugConfigService::class);
        $plugConfig->method('extractionChain')->willReturn($chain);
        $plugConfig->method('qualityApplyTo')->willReturn(['pdf']);
        $plugConfig->method('qualityMinLength')->willReturn(10);
        $plugConfig->method('qualityMinEntropy')->willReturn(3.0);

        return new FileProcessor(
            $tika,
            PdfPageReaderFactory::create($rasterizer, $layer, $ai, $this->dir),
            new TextCleaner(),
            $ai,
            $this->createStub(WhisperService::class),
            $this->createStub(VideoAnalysisService::class),
            new HeicConverter(new NullLogger()),
            new NullLogger(),
            $this->dir,
            10,
            3.0,
            '/nonexistent/ffmpeg',
            null,
            $structured,
            new ExtractionRegistry([], $plugConfig, new NullLogger()),
            $plugConfig,
            new ExtractionQualityGate($plugConfig, new TextCleaner(), new ExtractionSense(), $layer),
        );
    }

    private function deckWithOneReadableSlide(): StructuredTextExtractor
    {
        $structured = $this->createStub(StructuredTextExtractor::class);
        $structured->method('supports')->willReturn(true);
        $structured->method('extract')->willReturn(
            '## Slide 1 — Plan'."\n\n".self::PAGE
            ."\n\n".'## Slide 2 — Untitled'."\n\n".ReadingNote::PICTURE_ONLY_SLIDE
            ."\n\n".'## Slide 3 — Untitled'."\n\n".ReadingNote::PICTURE_ONLY_SLIDE,
        );

        return $structured;
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return array<string, string> chain key => verdict
     */
    private function verdicts(array $meta): array
    {
        return array_column($meta['attempts'] ?? [], 'verdict', 'key');
    }
}
