<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\AI\Service\AiFacade;
use App\Service\File\PdfPageReader;
use App\Service\File\PdfRasterizer;
use App\Service\File\PdfTextLayer;
use App\Service\File\ReaderOutage;
use App\Tests\Support\PdfPageReaderFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class PdfPageReaderTest extends TestCase
{
    private const TEXT_PAGE = 'The plan assumes 420 new customers in the first year and a gross margin of 31 percent.';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/page-reader-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        file_put_contents($this->dir.'/doc.pdf', '%PDF-1.4');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testAPdfWithTextOnEveryPageNeedsNoVision(): void
    {
        $rasterizer = $this->createMock(PdfRasterizer::class);
        $rasterizer->expects(self::never())->method('pagesToPng');
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::never())->method('analyzeImage');

        [$text, $meta] = $this->reader($rasterizer, [self::TEXT_PAGE, self::TEXT_PAGE], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame(self::TEXT_PAGE."\n\n".self::TEXT_PAGE, $text);
        self::assertSame('pdf_text_layer', $meta['strategy']);
        self::assertSame(2, $meta['pages_total']);
        self::assertSame(2, $meta['pages_read']);
    }

    /**
     * Only the picture pages cost a vision call, and the result keeps the
     * order of the document.
     */
    public function testOnlyPicturePagesGoToVisionAndBothSourcesMergeInPageOrder(): void
    {
        $rasterizer = $this->createMock(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->expects(self::once())->method('pagesToPng')
            ->with($this->dir.'/doc.pdf', [2, 4])
            ->willReturn([2 => $this->png('p2'), 4 => $this->png('p4')]);
        $rasterizer->method('getLastEngine')->willReturn('pdftoppm');

        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(2))->method('analyzeImage')->willReturnCallback(
            static fn (string $image): array => ['content' => str_contains($image, 'p2') ? 'Chart: churn by month' : 'Team photo caption'],
        );

        [$text, $meta] = $this->reader($rasterizer, [self::TEXT_PAGE, 'Footer 2', self::TEXT_PAGE, ''], $ai)
            ->read($this->dir.'/doc.pdf', 1, ['file' => 'doc.pdf']);

        self::assertSame(
            self::TEXT_PAGE."\n\nChart: churn by month\n\n".self::TEXT_PAGE."\n\nTeam photo caption",
            $text,
        );
        self::assertSame('rasterize_vision', $meta['strategy']);
        self::assertSame(4, $meta['pages_total']);
        self::assertSame(4, $meta['pages_read']);
        self::assertSame(2, $meta['pages_from_vision']);
        self::assertSame('doc.pdf', $meta['file']);
    }

    /**
     * Forty picture pages and a cap of ten: ten are read, and the result says
     * so instead of passing for the whole document.
     */
    public function testThePageCapLimitsVisionAndTheCountSaysSo(): void
    {
        $layer = array_map(static fn (int $n): string => 'Confidential - '.$n, range(1, 40));
        $rasterizer = $this->createMock(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->expects(self::once())->method('pagesToPng')
            ->with($this->dir.'/doc.pdf', range(1, 10))
            ->willReturnCallback(fn (): array => array_combine(range(1, 10), array_map(fn (int $n): string => $this->png('p'.$n), range(1, 10))));

        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(10))->method('analyzeImage')->willReturn(['content' => 'Revenue target: EUR 125000']);

        [$text, $meta] = $this->reader($rasterizer, $layer, $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame(40, $meta['pages_total']);
        self::assertSame(10, $meta['pages_read']);
        self::assertStringContainsString('Revenue target: EUR 125000', $text);
        // The pages nobody looked at keep the scraps of text they carry.
        self::assertStringContainsString('Confidential - 40', $text);
    }

    public function testPageImagesAreDeletedAfterTheRead(): void
    {
        $png = $this->png('p1');
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([1 => $png]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willReturn(['content' => 'Scanned letter text']);

        $this->reader($rasterizer, ['', self::TEXT_PAGE], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertFileDoesNotExist($png);
    }

    public function testVisionStopsWhenItsTimeIsUpAndKeepsWhatItRead(): void
    {
        $clock = new MockClock();
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([1 => $this->png('p1'), 2 => $this->png('p2'), 3 => $this->png('p3')]);

        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(2))->method('analyzeImage')->willReturnCallback(
            static function () use ($clock): array {
                $clock->sleep(PdfPageReader::VISION_BUDGET_SECONDS / 2 + 1);

                return ['content' => 'A page that took the model a long time to read.'];
            },
        );

        [, $meta] = $this->reader($rasterizer, ['', '', ''], $ai, $clock)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame(3, $meta['pages_total']);
        self::assertSame(2, $meta['pages_read']);
    }

    /**
     * A provider that needs longer than the whole budget to fail is asked
     * once. Not for the next page, and not again with the describe prompt.
     */
    public function testASlowFailingProviderIsNotAskedAgainOnceTheTimeIsUp(): void
    {
        $clock = new MockClock();
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([1 => $this->png('p1'), 2 => $this->png('p2'), 3 => $this->png('p3')]);

        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::once())->method('analyzeImage')->willReturnCallback(
            static function () use ($clock): never {
                $clock->sleep(PdfPageReader::VISION_BUDGET_SECONDS + 1);

                throw new \RuntimeException('timeout');
            },
        );

        [$text, $meta] = $this->reader($rasterizer, ['', '', ''], $ai, $clock)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame('', $text);
        self::assertSame('vision_failed', $meta['strategy']);
    }

    /**
     * Empty transcripts normally get a second pass with the describe
     * prompt. Not when the first pass already used the time up.
     */
    public function testTheDescribePassDoesNotStartAfterTheTimeIsUp(): void
    {
        $clock = new MockClock();
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([1 => $this->png('p1'), 2 => $this->png('p2')]);

        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(2))->method('analyzeImage')->willReturnCallback(
            static function () use ($clock): array {
                $clock->sleep(PdfPageReader::VISION_BUDGET_SECONDS / 2 + 1);

                return ['content' => ''];
            },
        );

        [$text] = $this->reader($rasterizer, ['', ''], $ai, $clock)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame('', $text);
    }

    /**
     * The first page comes back empty, then the provider fails twice and is
     * counted as down. The describe pass would only ask it again: it is skipped.
     */
    public function testTheDescribePassIsSkippedAfterTheProviderWentDown(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([1 => $this->png('p1'), 2 => $this->png('p2'), 3 => $this->png('p3'), 4 => $this->png('p4')]);

        $calls = 0;
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(3))->method('analyzeImage')->willReturnCallback(
            static function () use (&$calls): array {
                if (++$calls > 1) {
                    throw new \RuntimeException('503');
                }

                return ['content' => ''];
            },
        );

        [$text, $meta] = $this->reader($rasterizer, ['', '', '', ''], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame('', $text);
        self::assertTrue(ReaderOutage::in($meta), 'Three pages nobody looked at pass for pages without text.');
    }

    /** @return iterable<string, array{list<string|null>, bool}> what the model says to each call, null for an error */
    public static function answersWithoutText(): iterable
    {
        yield 'every page is blank' => [['', '', '', ''], false];
        yield 'the model goes down before it describes a page' => [['', '', null, null], true];
        yield 'one page got no answer' => [['', null, '', null], true];
    }

    /** @param list<string|null> $answers */
    #[DataProvider('answersWithoutText')]
    public function testAnEmptyReadingSaysWhetherEveryPageWasSeen(array $answers, bool $outage): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([1 => $this->png('p1'), 2 => $this->png('p2')]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willReturnCallback(static function () use (&$answers): array {
            return ['content' => array_shift($answers) ?? throw new \RuntimeException('503')];
        });

        [$text, $meta] = $this->reader($rasterizer, ['', ''], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame('', $text);
        self::assertSame($outage, ReaderOutage::in($meta));
    }

    /**
     * The text of the file could not be read, so the first pages go to
     * vision as before. The page count is asked for on its own, and the
     * result says that 2 of 40 pages were read.
     */
    public function testWithoutATextLayerThePageCountStillSaysWhatWasLeftOut(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(2);
        $rasterizer->method('pdfToPng')->willReturn([$this->png('p1'), $this->png('p2')]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willReturn(['content' => self::TEXT_PAGE]);

        [$text, $meta] = $this->reader($rasterizer, null, $ai, pageCount: 40)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame(self::TEXT_PAGE."\n\n".self::TEXT_PAGE, $text);
        self::assertSame(40, $meta['pages_total']);
        self::assertSame(2, $meta['pages_read']);
        self::assertArrayNotHasKey('pages_incomplete', $meta);
    }

    /**
     * Neither the text nor the page count could be read, and vision got as
     * many pages as the cap allows. The document may go on: the result says
     * so, and the gate keeps it as a partial read.
     */
    public function testAReadThatFilledThePageCapWithoutAPageCountIsFlagged(): void
    {
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willReturn(['content' => self::TEXT_PAGE]);

        $capped = $this->createStub(PdfRasterizer::class);
        $capped->method('pageCap')->willReturn(2);
        $capped->method('pdfToPng')->willReturn([$this->png('p1'), $this->png('p2')]);
        [, $meta] = $this->reader($capped, null, $ai)->read($this->dir.'/doc.pdf', 1, []);
        self::assertTrue($meta['pages_incomplete']);
        self::assertArrayNotHasKey('pages_total', $meta);
        // The pages read are known all the same: the chain may have the total.
        self::assertSame(2, $meta['pages_read']);

        $short = $this->createStub(PdfRasterizer::class);
        $short->method('pageCap')->willReturn(10);
        $short->method('pdfToPng')->willReturn([$this->png('q1'), $this->png('q2')]);
        [, $meta] = $this->reader($short, null, $ai)->read($this->dir.'/doc.pdf', 1, []);
        self::assertArrayNotHasKey('pages_incomplete', $meta);
    }

    /**
     * No page count, three pages rendered, and the provider went down after
     * the first: two pages are known to be missing. One long transcript must
     * not pass for the whole document.
     */
    public function testWithoutAPageCountAnUnansweredPageMakesTheReadIncomplete(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pdfToPng')->willReturn([$this->png('p1'), $this->png('p2'), $this->png('p3')]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willReturnOnConsecutiveCalls(
            ['content' => self::TEXT_PAGE],
            self::throwException(new \RuntimeException('provider down')),
            self::throwException(new \RuntimeException('provider down')),
        );

        [$text, $meta] = $this->reader($rasterizer, null, $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame(self::TEXT_PAGE, $text);
        self::assertTrue($meta['pages_incomplete']);
        self::assertSame(1, $meta['pages_read']);
    }

    /**
     * No page count, and the rendering was cut off by its time limit: the
     * pages that were written are read, and the document may go on.
     */
    public function testWithoutAPageCountACutRenderingMakesTheReadIncomplete(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pdfToPng')->willReturn([$this->png('p1'), $this->png('p2')]);
        $rasterizer->method('lastRunWasCut')->willReturn(true);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willReturn(['content' => self::TEXT_PAGE]);

        [, $meta] = $this->reader($rasterizer, null, $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertTrue($meta['pages_incomplete']);
    }

    /**
     * A page whose fonts have no character map is long and says nothing.
     * It goes to vision like a picture, and its glyph codes stay out of the
     * text, also when vision reads something shorter.
     */
    public function testAPageOfBrokenGlyphsGoesToVisionAndItsGlyphsAreDropped(): void
    {
        $broken = str_repeat('(cid:12)(cid:7)(cid:431) ', 30);
        $rasterizer = $this->createMock(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->expects(self::once())->method('pagesToPng')
            ->with($this->dir.'/doc.pdf', [2])
            ->willReturn([2 => $this->png('p2')]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willReturn(['content' => 'Balance sheet as of 31 December']);

        [$text, $meta] = $this->reader($rasterizer, [self::TEXT_PAGE, $broken], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame(self::TEXT_PAGE."\n\nBalance sheet as of 31 December", $text);
        self::assertSame(2, $meta['pages_read']);
    }

    /**
     * When vision cannot help either, the broken glyphs still do not pass
     * for text: the readable page is returned and the other counts as unread.
     */
    public function testBrokenGlyphsAreNotReturnedWhenVisionFails(): void
    {
        $broken = str_repeat('(cid:12)(cid:7)(cid:431) ', 30);
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([2 => $this->png('p2')]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willThrowException(new \RuntimeException('503'));

        [$text, $meta] = $this->reader($rasterizer, [self::TEXT_PAGE, $broken], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame(self::TEXT_PAGE, $text);
        self::assertSame(2, $meta['pages_total']);
        self::assertSame(1, $meta['pages_read']);
    }

    /**
     * A provider that is down answers every page with the same error. Two in
     * a row are enough to know; the text the PDF carries is still returned.
     */
    public function testAProviderThatIsDownIsNotAskedForEveryPage(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([2 => $this->png('p2'), 3 => $this->png('p3'), 4 => $this->png('p4')]);

        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(2))->method('analyzeImage')->willThrowException(new \RuntimeException('503'));

        [$text, $meta] = $this->reader($rasterizer, [self::TEXT_PAGE, '', '', ''], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame(self::TEXT_PAGE, $text);
        self::assertSame('pdf_text_layer', $meta['strategy']);
        self::assertTrue($meta['vision_failed']);
        self::assertSame(4, $meta['pages_total']);
        self::assertSame(1, $meta['pages_read']);
    }

    public function testAPdfThatCannotBeRasterizedKeepsItsOwnText(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([]);

        [$text, $meta] = $this->reader($rasterizer, [self::TEXT_PAGE, ''], $this->createStub(AiFacade::class))
            ->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame(self::TEXT_PAGE, $text);
        self::assertSame(1, $meta['pages_read']);
    }

    public function testNothingReadableAndNoPicturesIsARasterizeFailure(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([]);

        [$text, $meta] = $this->reader($rasterizer, ['', ''], $this->createStub(AiFacade::class))
            ->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame('', $text);
        self::assertSame('rasterize_failed', $meta['strategy']);
    }

    /**
     * A picture page a model looked at and found empty is a page that was
     * read: a photo has no text, and that is the truth about it.
     */
    public function testAPictureWithoutTextCountsAsRead(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([2 => $this->png('p2')]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willReturn(['content' => 'There is no visible text in the image.']);

        [$text, $meta] = $this->reader($rasterizer, [self::TEXT_PAGE, ''], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame(self::TEXT_PAGE, $text);
        self::assertSame(2, $meta['pages_read']);
    }

    /**
     * A model that spends its token limit on reasoning never got to the text
     * of the page. That is a missing page, not an empty one.
     */
    public function testAPageWhoseAnswerWasCutOffDoesNotCountAsRead(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([2 => $this->png('p2'), 3 => $this->png('p3')]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('analyzeImage')->willReturnOnConsecutiveCalls(
            ['content' => '', 'answer_cut' => true],
            ['content' => 'Chart: churn by month', 'answer_cut' => false],
        );

        [$text, $meta] = $this->reader($rasterizer, [self::TEXT_PAGE, '', ''], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertStringContainsString('Chart: churn by month', $text);
        self::assertSame(3, $meta['pages_total']);
        self::assertSame(2, $meta['pages_read']);
    }

    /**
     * @param list<string>|null $layer the text the PDF carries per page
     */
    private function reader(PdfRasterizer $rasterizer, ?array $layer, AiFacade $ai, ?MockClock $clock = null, ?int $pageCount = null): PdfPageReader
    {
        $textLayer = $this->createStub(PdfTextLayer::class);
        $textLayer->method('pages')->willReturn($layer);
        $textLayer->method('pageCount')->willReturn($pageCount);

        return PdfPageReaderFactory::create($rasterizer, $textLayer, $ai, $this->dir, $clock);
    }

    public function testAnEmptyPageIsEmptyWithoutAskingTheModel(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([1 => $this->page('p1'), 2 => $this->page('p2')]);
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::never())->method('analyzeImage');

        [$text, $meta] = $this->reader($rasterizer, ['', ''], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame('', $text);
        self::assertFalse(ReaderOutage::in($meta), 'An empty document passes for one that could not be read.');
    }

    public function testAnEmptyPageBetweenPicturesCountsAsRead(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(10);
        $rasterizer->method('pagesToPng')->willReturn([1 => $this->page('p1', [40, 60]), 2 => $this->page('p2'), 3 => $this->page('p3', [0, 0])]);
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(2))->method('analyzeImage')->willReturnCallback(static fn (string $image): array => ['content' => 'Read '.$image]);

        [$text, $meta] = $this->reader($rasterizer, ['', '', ''], $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame("Read p1.png\n\nRead p3.png", $text);
        self::assertSame([3, 3], [$meta['pages_total'], $meta['pages_read']]);
    }

    /** The cap is there for the cost of the model, and an empty page costs nothing. */
    public function testWhatComesAfterManyEmptyPagesIsRead(): void
    {
        $rasterizer = $this->createMock(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(2);
        $rasterizer->expects(self::exactly(2))->method('pagesToPng')->willReturnCallback(
            fn (string $path, array $pages): array => [1, 2] === $pages ? [1 => $this->page('p1'), 2 => $this->page('p2')] : [3 => $this->page('p3', [5, 5]), 4 => $this->page('p4', [5, 5])],
        );
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::exactly(2))->method('analyzeImage')->willReturn(['content' => 'Scan']);

        [$text, $meta] = $this->reader($rasterizer, array_fill(0, 6, ''), $ai)->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame("Scan\n\nScan", $text);
        self::assertSame([6, 4], [$meta['pages_total'], $meta['pages_read']]);
        self::assertSame([], glob($this->dir.'/*.png'));
    }

    public function testPagesNobodyHasSeenAreNoProofOfAnEmptyDocument(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(1);
        $rasterizer->method('pagesToPng')->willReturnCallback(fn (string $path, array $pages): array => [1] === $pages ? [1 => $this->page('p1')] : []);

        [$text, $meta] = $this->reader($rasterizer, ['', ''], $this->createStub(AiFacade::class))->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame('', $text);
        self::assertTrue(ReaderOutage::in($meta));
    }

    /** Nothing tells how many pages there are, and as many as the cap allows were empty. */
    public function testAnUnknownNumberOfPagesIsNoProofOfAnEmptyDocument(): void
    {
        $rasterizer = $this->createStub(PdfRasterizer::class);
        $rasterizer->method('pageCap')->willReturn(2);
        $rasterizer->method('pdfToPng')->willReturn([$this->page('p1'), $this->page('p2')]);

        [$text, $meta] = $this->reader($rasterizer, null, $this->createStub(AiFacade::class))->read($this->dir.'/doc.pdf', 1, []);

        self::assertSame('', $text);
        self::assertTrue(ReaderOutage::in($meta));
    }

    /** @param array{int, int}|null $dot where something is on the page, hardly darker than the page */
    private function page(string $name, ?array $dot = null): string
    {
        $picture = imagecreatetruecolor(80, 110);
        imagefill($picture, 0, 0, 0xFFFFFF);
        if (null !== $dot) {
            imagesetpixel($picture, $dot[0], $dot[1], 0xFEFEFE);
        }
        $path = $this->dir.'/'.$name.'.png';
        imagepng($picture, $path);

        return $path;
    }

    private function png(string $name): string
    {
        $path = $this->dir.'/'.$name.'.png';
        file_put_contents($path, 'png');

        return $path;
    }
}
