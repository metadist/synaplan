<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File\Office;

use App\Service\File\Office\PptxTextReader;
use PhpOffice\PhpPresentation\IOFactory;
use PhpOffice\PhpPresentation\PhpPresentation;
use PHPUnit\Framework\TestCase;

final class PptxTextReaderTest extends TestCase
{
    private const NS = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
        .'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" '
        .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
        .'xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"';

    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/deck-'.bin2hex(random_bytes(4)).'.pptx';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /**
     * The reported deck: designers put text into groups and tables. The old
     * reader looked at top-level text boxes only and called every slide
     * "Untitled".
     */
    public function testTextInsideGroupsAndTablesIsRead(): void
    {
        $presentation = new PhpPresentation();
        $slide = $presentation->getActiveSlide();
        $group = $slide->createGroup();
        $group->createRichTextShape()->createTextRun('Market size: EUR 12 million by 2028');
        $table = $slide->createTableShape(2);
        $row = $table->createRow();
        $row->nextCell()->createTextRun('Revenue year 1');
        $row->nextCell()->createTextRun('100000');
        IOFactory::createWriter($presentation, 'PowerPoint2007')->save($this->path);

        $slides = (new PptxTextReader())->slides($this->path);

        self::assertCount(1, $slides);
        self::assertSame('Market size: EUR 12 million by 2028', $slides[0]->title);
        self::assertSame(['| Revenue year 1 | 100000 |'], $slides[0]->lines);
    }

    public function testTitlePlaceholderIsTheTitleAndSlideFurnitureIsLeftOut(): void
    {
        $this->writeDeck([
            'ppt/slides/slide1.xml' => $this->slideXml(
                $this->shape('Body line above the title')
                .$this->shape('Quarterly plan', 'title')
                .$this->shape('Confidential', 'ftr')
                .$this->shape('7', 'sldNum'),
            ),
        ]);

        $slide = (new PptxTextReader())->slides($this->path)[0];

        self::assertSame('Quarterly plan', $slide->title);
        self::assertSame(['Body line above the title'], $slide->lines);
    }

    public function testSlidesComeInShowOrderNotFileOrder(): void
    {
        $this->writeDeck(
            [
                'ppt/slides/slide1.xml' => $this->slideXml($this->shape('Shown second')),
                'ppt/slides/slide2.xml' => $this->slideXml($this->shape('Shown first')),
            ],
            order: ['slide2.xml', 'slide1.xml'],
        );

        $slides = (new PptxTextReader())->slides($this->path);

        self::assertSame(['Shown first', 'Shown second'], [$slides[0]->title, $slides[1]->title]);
        self::assertSame([1, 2], [$slides[0]->number, $slides[1]->number]);
    }

    public function testSpeakerNotesAreReadWithoutTheSlideNumber(): void
    {
        $this->writeDeck([
            'ppt/slides/slide1.xml' => $this->slideXml($this->shape('Cover')),
            'ppt/slides/_rels/slide1.xml.rels' => $this->relsXml([
                'rId1' => [self::REL.'/notesSlide', '../notesSlides/notesSlide1.xml'],
            ]),
            'ppt/notesSlides/notesSlide1.xml' => '<p:notes '.self::NS.'><p:cSld><p:spTree>'
                .$this->shape('Open with the customer story', 'body')
                .$this->shape('1', 'sldNum')
                .'</p:spTree></p:cSld></p:notes>',
        ]);

        self::assertSame('Open with the customer story', (new PptxTextReader())->slides($this->path)[0]->notes);
    }

    /**
     * A chart looks like a picture on the slide, but the deck keeps the
     * numbers it was drawn from.
     */
    public function testChartNumbersAreReadFromTheChartPart(): void
    {
        $chart = '<c:chartSpace '.self::NS.'><c:chart>'
            .'<c:title><c:tx><c:rich><a:p><a:r><a:t>Revenue by year</a:t></a:r></a:p></c:rich></c:tx></c:title>'
            .'<c:plotArea><c:barChart><c:ser>'
            .'<c:tx><c:strRef><c:strCache><c:pt idx="0"><c:v>EUR</c:v></c:pt></c:strCache></c:strRef></c:tx>'
            .'<c:cat><c:strRef><c:strCache><c:pt idx="0"><c:v>2026</c:v></c:pt><c:pt idx="1"><c:v>2027</c:v></c:pt></c:strCache></c:strRef></c:cat>'
            .'<c:val><c:numRef><c:numCache><c:pt idx="0"><c:v>125000</c:v></c:pt><c:pt idx="1"><c:v>250000.50</c:v></c:pt></c:numCache></c:numRef></c:val>'
            .'</c:ser></c:barChart>'
            .'<c:valAx><c:title><c:tx><c:rich><a:p><a:r><a:t>Axis title</a:t></a:r></a:p></c:rich></c:tx></c:title></c:valAx>'
            .'</c:plotArea></c:chart></c:chartSpace>';

        $this->writeDeck([
            'ppt/slides/slide1.xml' => $this->slideXml(
                $this->shape('Financials', 'title')
                .'<p:graphicFrame><a:graphic><a:graphicData><c:chart r:id="rId7"/></a:graphicData></a:graphic></p:graphicFrame>',
            ),
            'ppt/slides/_rels/slide1.xml.rels' => $this->relsXml([
                'rId7' => [self::REL.'/chart', '../charts/chart1.xml'],
            ]),
            'ppt/charts/chart1.xml' => $chart,
        ]);

        $slide = (new PptxTextReader())->slides($this->path)[0];

        self::assertSame(['Chart: Revenue by year', 'EUR: 2026 = 125000; 2027 = 250000.5'], $slide->lines);
    }

    /**
     * A year of weekly figures is one chart. Every week reaches the text.
     */
    public function testAChartOfFiftyTwoWeeksKeepsEveryWeek(): void
    {
        $this->writeChartDeck($this->seriesXml('Sales', array_map(static fn (int $week): string => (string) ($week * 100), range(1, 52))));

        $line = (new PptxTextReader())->slides($this->path)[0]->lines[1];

        self::assertStringStartsWith('Sales: 1 = 100; 2 = 200;', $line);
        self::assertStringEndsWith('51 = 5100; 52 = 5200', $line);
        self::assertStringNotContainsString('not shown', $line);
    }

    /**
     * The figure in the answer is the figure in the deck: no rounding to
     * zero, no lost digits, no float notation of its own.
     */
    public function testChartFiguresAreKeptDigitForDigit(): void
    {
        $this->writeChartDeck($this->seriesXml('Rates', ['0.00001', '12345678901234567890', '12.50', '100.0', '1.5E-7', '-0.250']));

        $line = (new PptxTextReader())->slides($this->path)[0]->lines[1];

        self::assertSame('Rates: 1 = 0.00001; 2 = 12345678901234567890; 3 = 12.5; 4 = 100; 5 = 1.5E-7; 6 = -0.25', $line);
    }

    /**
     * An axis with two levels: quarters under years. Each level numbers its
     * points from zero, and a year is named only where it starts. Every
     * figure keeps its year and its quarter.
     */
    public function testCategoryLabelsKeepEveryLevelOfTheAxis(): void
    {
        $quarters = '';
        foreach (['Q1', 'Q2', 'Q3', 'Q4', 'Q1', 'Q2'] as $index => $quarter) {
            $quarters .= '<c:pt idx="'.$index.'"><c:v>'.$quarter.'</c:v></c:pt>';
        }
        $values = '';
        foreach ([10, 20, 30, 40, 50, 60] as $index => $value) {
            $values .= '<c:pt idx="'.$index.'"><c:v>'.$value.'</c:v></c:pt>';
        }
        $this->writeChartDeck(
            '<c:ser><c:tx><c:strRef><c:strCache><c:pt idx="0"><c:v>Revenue</c:v></c:pt></c:strCache></c:strRef></c:tx>'
            .'<c:cat><c:multiLvlStrRef><c:multiLvlStrCache>'
            .'<c:lvl>'.$quarters.'</c:lvl>'
            .'<c:lvl><c:pt idx="0"><c:v>2026</c:v></c:pt><c:pt idx="4"><c:v>2027</c:v></c:pt></c:lvl>'
            .'</c:multiLvlStrCache></c:multiLvlStrRef></c:cat>'
            .'<c:val><c:numRef><c:numCache>'.$values.'</c:numCache></c:numRef></c:val></c:ser>',
        );

        $line = (new PptxTextReader())->slides($this->path)[0]->lines[1];

        self::assertSame(
            'Revenue: 2026 / Q1 = 10; 2026 / Q2 = 20; 2026 / Q3 = 30; 2026 / Q4 = 40; 2027 / Q1 = 50; 2027 / Q2 = 60',
            $line,
        );
    }

    /**
     * Three levels, and outer groups of different sizes: each point takes
     * the group that started last at or before it, on every level. A point
     * before the first group of a level has no name from that level.
     */
    public function testEveryLevelOfADeepAxisFollowsItsOwnGroups(): void
    {
        $months = '';
        $values = '';
        foreach (['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul'] as $index => $month) {
            $months .= '<c:pt idx="'.$index.'"><c:v>'.$month.'</c:v></c:pt>';
            $values .= '<c:pt idx="'.$index.'"><c:v>'.($index + 1).'</c:v></c:pt>';
        }
        $this->writeChartDeck(
            '<c:ser><c:tx><c:strRef><c:strCache><c:pt idx="0"><c:v>Units</c:v></c:pt></c:strCache></c:strRef></c:tx>'
            .'<c:cat><c:multiLvlStrRef><c:multiLvlStrCache>'
            .'<c:lvl>'.$months.'</c:lvl>'
            .'<c:lvl><c:pt idx="1"><c:v>Q1</c:v></c:pt><c:pt idx="3"><c:v>Q2</c:v></c:pt><c:pt idx="6"><c:v>Q3</c:v></c:pt></c:lvl>'
            .'<c:lvl><c:pt idx="0"><c:v>2026</c:v></c:pt><c:pt idx="6"><c:v>2027</c:v></c:pt></c:lvl>'
            .'</c:multiLvlStrCache></c:multiLvlStrRef></c:cat>'
            .'<c:val><c:numRef><c:numCache>'.$values.'</c:numCache></c:numRef></c:val></c:ser>',
        );

        $line = (new PptxTextReader())->slides($this->path)[0]->lines[1];

        self::assertSame(
            'Units: 2026 / Jan = 1; 2026 / Q1 / Feb = 2; 2026 / Q1 / Mar = 3; 2026 / Q2 / Apr = 4; '
            .'2026 / Q2 / May = 5; 2026 / Q2 / Jun = 6; 2027 / Q3 / Jul = 7',
            $line,
        );
    }

    /**
     * A plot of thousands of points is cut, and the text says by how much.
     */
    public function testAChartCutAtTheLimitSaysHowMuchIsMissing(): void
    {
        $series = $this->seriesXml('Samples', array_map(strval(...), range(1, 620)));
        for ($extra = 2; $extra <= 53; ++$extra) {
            $series .= $this->seriesXml('Series '.$extra, ['1']);
        }
        $this->writeChartDeck($series);

        $lines = (new PptxTextReader())->slides($this->path)[0]->lines;

        self::assertStringEndsWith('500 = 500; (120 more values not shown)', $lines[1]);
        self::assertSame('(3 more series not shown)', end($lines));
        self::assertCount(52, $lines);
    }

    public function testPicturesAreCountedAndTheirDescriptionKept(): void
    {
        $this->writeDeck([
            'ppt/slides/slide1.xml' => $this->slideXml(
                '<p:pic><p:nvPicPr><p:cNvPr id="4" name="Picture 3" descr="Bar chart of churn by month"/></p:nvPicPr>'
                .'<p:blipFill><a:blip r:embed="rId2"/></p:blipFill></p:pic>',
            ),
            'ppt/slides/slide2.xml' => $this->slideXml(
                '<p:pic><p:nvPicPr><p:cNvPr id="4" name="Picture 3"/></p:nvPicPr><p:blipFill><a:blip r:embed="rId2"/></p:blipFill></p:pic>',
            ),
        ]);

        $slides = (new PptxTextReader())->slides($this->path);

        self::assertSame(1, $slides[0]->pictures);
        self::assertSame('[Picture: Bar chart of churn by month]', $slides[0]->title);
        self::assertSame(1, $slides[1]->pictures);
        self::assertFalse($slides[1]->hasText());
    }

    public function testAPartWithADocumentTypeIsNotParsed(): void
    {
        $this->writeDeck([
            'ppt/slides/slide1.xml' => '<!DOCTYPE p:sld [<!ENTITY x "expanded">]>'.$this->slideXml($this->shape('&x;')),
        ]);

        $slides = (new PptxTextReader())->slides($this->path);

        self::assertCount(1, $slides);
        self::assertFalse($slides[0]->hasText());
    }

    public function testAFileThatIsNotAZipIsRefused(): void
    {
        file_put_contents($this->path, 'not a presentation');

        $this->expectException(\RuntimeException::class);
        (new PptxTextReader())->slides($this->path);
    }

    /**
     * @param array<string, string> $parts slide parts and anything they point at
     * @param list<string>|null     $order slide file names in show order; file order when null
     */
    private function writeDeck(array $parts, ?array $order = null): void
    {
        $order ??= array_map(
            basename(...),
            array_values(array_filter(array_keys($parts), static fn (string $name): bool => 1 === preg_match('#^ppt/slides/slide\d+\.xml$#', $name))),
        );

        $ids = '';
        $relations = [];
        foreach ($order as $index => $file) {
            $relationId = 'rId'.($index + 1);
            $ids .= '<p:sldId id="'.(256 + $index).'" r:id="'.$relationId.'"/>';
            $relations[$relationId] = [self::REL.'/slide', 'slides/'.$file];
        }

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('ppt/presentation.xml', '<p:presentation '.self::NS.'><p:sldIdLst>'.$ids.'</p:sldIdLst></p:presentation>');
        $zip->addFromString('ppt/_rels/presentation.xml.rels', $this->relsXml($relations));
        foreach ($parts as $name => $xml) {
            $zip->addFromString($name, $xml);
        }
        $zip->close();
    }

    /**
     * A one-slide deck with a title and a chart of these series: lines are `Chart`, then one per series.
     */
    private function writeChartDeck(string $series): void
    {
        $this->writeDeck([
            'ppt/slides/slide1.xml' => $this->slideXml(
                $this->shape('Figures', 'title')
                .'<p:graphicFrame><a:graphic><a:graphicData><c:chart r:id="rId7"/></a:graphicData></a:graphic></p:graphicFrame>',
            ),
            'ppt/slides/_rels/slide1.xml.rels' => $this->relsXml([
                'rId7' => [self::REL.'/chart', '../charts/chart1.xml'],
            ]),
            'ppt/charts/chart1.xml' => '<c:chartSpace '.self::NS.'><c:chart><c:plotArea><c:lineChart>'.$series.'</c:lineChart></c:plotArea></c:chart></c:chartSpace>',
        ]);
    }

    /**
     * @param list<string> $values cached values, as the deck stores them
     */
    private function seriesXml(string $name, array $values): string
    {
        $points = '';
        foreach ($values as $index => $value) {
            $points .= '<c:pt idx="'.$index.'"><c:v>'.$value.'</c:v></c:pt>';
        }

        return '<c:ser><c:tx><c:strRef><c:strCache><c:pt idx="0"><c:v>'.$name.'</c:v></c:pt></c:strCache></c:strRef></c:tx>'
            .'<c:val><c:numRef><c:numCache>'.$points.'</c:numCache></c:numRef></c:val></c:ser>';
    }

    private function slideXml(string $shapes): string
    {
        return '<p:sld '.self::NS.'><p:cSld><p:spTree>'.$shapes.'</p:spTree></p:cSld></p:sld>';
    }

    private function shape(string $text, ?string $placeholder = null): string
    {
        $ph = null === $placeholder ? '' : '<p:nvPr><p:ph type="'.$placeholder.'"/></p:nvPr>';

        return '<p:sp><p:nvSpPr>'.$ph.'</p:nvSpPr><p:txBody><a:p><a:r><a:t>'.$text.'</a:t></a:r></a:p></p:txBody></p:sp>';
    }

    /**
     * @param array<string, array{0: string, 1: string}> $relations id => [type, target]
     */
    private function relsXml(array $relations): string
    {
        $xml = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($relations as $id => [$type, $target]) {
            $xml .= '<Relationship Id="'.$id.'" Type="'.$type.'" Target="'.$target.'"/>';
        }

        return $xml.'</Relationships>';
    }
}
