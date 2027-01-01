<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\InFile;

use App\Service\Document\InFile\OfficeText;
use App\Tests\Support\OfficeFileFixture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OfficeTextTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/office-text-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    public function testEveryPartWithTextIsThereAndEachParagraphHasANumber(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir));

        $this->assertSame([
            ['Body', 'Heading1', 0, 'Offer'],
            ['Body', '', 0, 'The price is 1200 EUR, paid in May.'],
            ['Body', '', 1, 'Boat'],
            ['Body', '', 1, '1200 EUR'],
            ['Body', '', 2, 'Oars'],
            ['Body', '', 2, '40 EUR'],
            ['Body', '', 0, 'Box: 1200 EUR'],
            ['Body', 'ListParagraph', 0, "First\tpoint"],
            ['Header', 'Header', 0, 'Marlene Boats, 1200 EUR'],
            ['Footnotes', '', 0, 'Without delivery.'],
        ], array_map(static fn (array $line): array => [$line['area'], $line['look'], $line['row'], $line['text']], $text->lines()));
        $this->assertSame('docx', $text->format());
        $this->assertStringStartsWith("Offer\nThe price is 1200 EUR", $text->plain());
    }

    /** The one promise of this way: what nobody asked for is, byte for byte, what it was. */
    public function testAReplacementKeepsTheFormattingAndEveryOtherPartOfTheFile(): void
    {
        $before = $this->parts(OfficeFileFixture::word($this->dir));
        $text = $this->open(OfficeFileFixture::word($this->dir));

        $this->assertCount(4, $text->replace('1200 EUR', '1350 EUR'), 'Text, table, text box and header.');
        $after = $this->saved($text);

        $changed = array_keys(array_filter($after, static fn (string $bytes, string $name): bool => $bytes !== $before[$name], \ARRAY_FILTER_USE_BOTH));
        $this->assertSame(['word/document.xml', 'word/header1.xml'], $changed);
        $this->assertSame(array_keys($before), array_keys($after));
        $body = $after['word/document.xml'];
        $this->assertStringContainsString('<w:r><w:rPr><w:b/><w:color w:val="C00000"/></w:rPr><w:t>1350</w:t></w:r>', $body, 'Still bold and red.');
        $this->assertSame(str_replace('1200', '1350', $before['word/document.xml']), trim($body));
        $this->assertSame(2, substr_count($body, 'Box: 1350 EUR'), 'Word and older programs read a text box in two places.');
    }

    /** Typed by a person or a model: another space, hyphen or quote is no other text. */
    #[TestWith(["10\u{00A0}%", '10 %', '12 %', "12\u{00A0}%"])]
    #[TestWith(['the „Marlene“ class', 'the "Marlene" class', 'the "Lotte" class', 'the „Lotte“ class'])]
    #[TestWith(['a & b < c', 'b < c', 'b > d', 'a & b > d'])]
    #[TestWith(['Straße in Zürich', 'Zürich', 'Genève', 'Straße in Genève'])]
    public function testWhatMeansTheSameIsFound(string $written, string $search, string $with, string $expected): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:p><w:r><w:t>'.htmlspecialchars($written).'</w:t></w:r></w:p>'));

        $this->assertSame([1 => 1], $text->replace($search, $with));
        $this->assertSame($expected, $text->lines()[0]['text']);
    }

    public function testTextThatIsNotThereChangesNothing(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir));
        $before = $text->lines();

        $this->assertSame([], $text->replace('1200 eur', '900 EUR'), 'Upper and lower case count.');
        $this->assertSame($before, $text->lines());
    }

    public function testARewrittenParagraphKeepsTheFormattingOfTheWordsThatStay(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir));
        $number = $this->numberOf($text, 'The price is 1200 EUR, paid in May.');

        $this->assertTrue($text->write($number, 'The full price is 1200 EUR, to be paid in June.'));
        $body = $this->saved($text)['word/document.xml'];

        $this->assertStringContainsString('<w:t xml:space="preserve">The full price is </w:t>', $body);
        $this->assertStringContainsString('<w:color w:val="C00000"/></w:rPr><w:t>1200</w:t>', $body);
        $this->assertStringContainsString('EUR, to be paid in June.</w:t>', $body);
    }

    /** A tab keeps the number and the point of a list apart. Nobody can say where it belongs in another text. */
    public function testATabOrLineBreakNeverMoves(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir));
        $number = $this->numberOf($text, "First\tpoint");

        $this->assertFalse($text->write($number, 'One point'));
        $this->assertSame("First\tpoint", $this->line($text, $number));
        $this->assertSame([], $text->replace("First\tpoint", 'x'));
        $this->assertTrue($text->write($number, "Second\tstep"));
        $this->assertSame("Second\tstep", $this->line($text, $number));
    }

    public function testANewParagraphLooksLikeTheNamedOne(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir));
        $heading = $this->numberOf($text, 'Offer');
        $plain = $this->numberOf($text, 'The price is 1200 EUR, paid in May.');

        $added = $text->add($plain, OfficeText::AFTER, ['Terms', 'Tom & Co.'], $heading);
        $this->assertNotNull($added);
        $this->assertSame(['Offer', 'The price is 1200 EUR, paid in May.', 'Terms', 'Tom & Co.', 'Boat'], \array_slice(array_column($text->lines(), 'text'), 0, 5));
        $this->assertSame([$added[0] => 1], $text->replace('Terms', 'Our terms'));
        $this->assertTrue($text->write($added[1], 'Tom & Cie.'), 'Its number works like every other one.');
        $line = static fn (string $text): string => '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>'.$text.'</w:t></w:r></w:p>';
        $body = $this->saved($text)['word/document.xml'];
        $this->assertStringContainsString($line('Our terms'), $body);
        $this->assertStringContainsString($line('Offer'), $body, 'The one it looks like keeps its look.');
    }

    /** A tracked change belongs to one paragraph, and its number is there once. */
    public function testANewParagraphTakesNoTrackedChangeAlong(): void
    {
        $mark = '<w:rPr><w:ins w:id="7" w:author="Ada"/><w:b/></w:rPr>';
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:p><w:pPr>'.$mark.'</w:pPr><w:r>'.str_replace('7', '8', $mark).'<w:t>Offer</w:t></w:r></w:p>'));

        $text->add(1, OfficeText::AFTER, ['Terms'], 1);
        $body = $this->saved($text)['word/document.xml'];
        $this->assertStringContainsString('<w:p><w:pPr><w:rPr><w:b/></w:rPr></w:pPr><w:r><w:rPr><w:b/></w:rPr><w:t>Terms</w:t></w:r></w:p>', $body);
        $this->assertSame([1, 1], [substr_count($body, 'w:id="7"'), substr_count($body, 'w:id="8"')]);
    }

    public function testAPartWhoseKindOnlyItsEndingTellsIsFound(): void
    {
        $type = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';
        $space = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $text = $this->open(OfficeFileFixture::archive($this->dir.'/plain.docx', [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="XML" ContentType="'.$type.'"/><Override PartName="/docProps/app.xml" ContentType="application/xml"/></Types>',
            'docProps/app.xml' => '<w:p xmlns:w="'.$space.'"><w:r><w:t>Not the document</w:t></w:r></w:p>',
            'word/document.xml' => '<w:document xmlns:w="'.$space.'"><w:body><w:p><w:r><w:t>Hello</w:t></w:r></w:p></w:body></w:document>',
        ]));

        $this->assertSame(['Hello'], array_column($text->lines(), 'text'));
    }

    public function testANewParagraphCanStandBelowATable(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir));
        $cell = $this->numberOf($text, '40 EUR');
        $plain = $this->numberOf($text, 'The price is 1200 EUR, paid in May.');

        $this->assertNull($text->add($plain, OfficeText::AFTER_TABLE, ['x'], $plain), 'It stands in no table.');
        $text->add($cell, OfficeText::AFTER_TABLE, ['All prices with tax.'], $plain);
        $this->assertStringContainsString('</w:tbl><w:p><w:r><w:t>All prices with tax.</w:t></w:r></w:p>', $this->saved($text)['word/document.xml']);
    }

    public function testARemovedParagraphLeavesWhatTheFileNeeds(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir));
        $cell = $this->numberOf($text, '40 EUR');
        $text->remove($this->numberOf($text, 'Offer'));
        $text->remove($cell);

        $this->assertNotContains('Offer', array_column($text->lines(), 'text'));
        $this->assertNotContains('40 EUR', array_column($text->lines(), 'text'));
        $body = $this->saved($text)['word/document.xml'];
        $this->assertSame(4, substr_count($body, '<w:tc>'));
        $this->assertSame(4, preg_match_all('#<w:tc>(?:(?!</w:tc>).)*<w:p>#', $body), 'Word calls a file with an empty cell broken.');
        $this->assertStringContainsString('<w:sectPr>', $body);
    }

    /** Word takes two tables in a row for one, and repairs a cell that ends with a table. */
    public function testAParagraphWordNeedsNextToATableStaysWithoutItsText(): void
    {
        $line = static fn (string $text): string => '<w:p><w:r><w:t>'.$text.'</w:t></w:r></w:p>';
        $table = static fn (string $inside): string => '<w:tbl><w:tr><w:tc>'.$inside.'</w:tc></w:tr></w:tbl>';
        $text = $this->open(OfficeFileFixture::word($this->dir, $table($line('Above').$table($line('Inner')).'<w:bookmarkStart w:id="1" w:name="x"/>'.$line('Below')).$line('Between').$table($line('Next')).$line('End').'<w:sectPr/>'));
        foreach (['Below', 'Between', 'End', 'Above'] as $gone) {
            self::assertTrue($text->remove($this->numberOf($text, $gone)));
        }

        $empty = '<w:p><w:r><w:t></w:t></w:r></w:p>';
        $this->assertStringContainsString(
            '<w:body>'.$table($table($line('Inner')).'<w:bookmarkStart w:id="1" w:name="x"/>'.$empty).$empty.$table($line('Next')).$empty.'<w:sectPr/>',
            str_replace('<w:t/>', '<w:t></w:t>', $this->saved($text)['word/document.xml']),
        );
    }

    public function testANewParagraphInATextBoxIsInBothOfItsCopies(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir));
        $box = $this->numberOf($text, 'Box: 1200 EUR');
        $text->add($box, OfficeText::AFTER, ['Valid until June'], $box);
        $text->replace('until June', 'until July');

        $this->assertSame(2, substr_count($this->saved($text)['word/document.xml'], '<w:p><w:r><w:t>Box: 1200 EUR</w:t></w:r></w:p><w:p><w:r><w:t>Valid until July</w:t></w:r></w:p>'));
    }

    /** Word writes the number of a page or a date anew. The words of a link or a table of contents are text. */
    public function testWhatWordFillsInIsNotChangedAndTheWordsOfALinkAre(): void
    {
        $run = static fn (string $inside): string => '<w:r>'.$inside.'</w:r>';
        $mark = static fn (string $type): string => '<w:r><w:fldChar w:fldCharType="'.$type.'"/></w:r>';
        $field = static fn (string $says, string $shows): string => $mark('begin').$run('<w:instrText xml:space="preserve"> '.$says.' </w:instrText>').$mark('separate').$shows.$mark('end');
        $say = static fn (string $text): string => $run('<w:t xml:space="preserve">'.$text.'</w:t>');
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:p>'.$say('Page ').$field('PAGE', $say('12')).$say(' of ').'<w:fldSimple w:instr=" NUMPAGES ">'.$say('12').'</w:fldSimple></w:p>'
            .'<w:p>'.$mark('begin').$run('<w:instrText> TOC \\h </w:instrText>').$mark('separate').$field('HYPERLINK \\l "a"', $say('Prices of 12 boats').$field('PAGEREF a', $say('12'))).'</w:p>'
            .'<w:p>'.$say('Sizes ').$field('REF a \\r', $say('12')).$say(' and ').$field('REF a', $say('12 boats')).$mark('end').'</w:p>'));

        $this->assertSame(['Page 12 of 12', 'Prices of 12 boats12', 'Sizes 12 and 12 boats'], \array_slice(array_column($text->lines(), 'text'), 0, 3));
        $this->assertSame([2 => 1, 3 => 1, 4 => 1], $text->replace('12', '14'), 'The last one is the header.');
        $this->assertSame(['Page 12 of 12', 'Prices of 14 boats12', 'Sizes 12 and 14 boats'], \array_slice(array_column($text->lines(), 'text'), 0, 3));
        $this->assertTrue($text->write(1, 'Seite 12 von 12'));
        $this->assertFalse($text->write(1, 'Seite 13 von 12'));
    }

    /** In Word a hyphen that keeps its word in one line is an element of its own. */
    #[TestWith(['long-term', 'short-term', '<w:r><w:t>A short</w:t><w:noBreakHyphen/><w:t>term plan</w:t></w:r>'])]
    #[TestWith(['term', 'time', '<w:r><w:t>A long</w:t><w:noBreakHyphen/><w:t>time plan</w:t></w:r>'])]
    #[TestWith(['long-', 'long-wave-', '<w:r><w:t>A long</w:t><w:noBreakHyphen/><w:t>wave-term plan</w:t></w:r>'])]
    #[TestWith(['long-term', 'longterm', '<w:r><w:t>A longterm</w:t><w:t xml:space="preserve"> plan</w:t></w:r>'])]
    #[TestWith(['long-term', 'long and firm', '<w:r><w:t>A long</w:t><w:t xml:space="preserve"> and firm</w:t><w:t xml:space="preserve"> plan</w:t></w:r>'])]
    public function testAHyphenThatHoldsAWordTogetherIsOneLikeAnyOther(string $search, string $with, string $expected): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:p><w:r><w:t>A long</w:t><w:noBreakHyphen/><w:t>term plan</w:t></w:r></w:p>'));

        $this->assertSame('A long-term plan', $text->lines()[0]['text']);
        $this->assertSame([1 => 1], $text->replace($search, $with));
        $this->assertSame(str_replace($search, $with, 'A long-term plan'), $text->lines()[0]['text']);
        $this->assertStringContainsString($expected, $this->saved($text)['word/document.xml']);
    }

    public function testTextBesideALoneHyphenLeavesItInPlace(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:p><w:r><w:noBreakHyphen/></w:r></w:p>'));

        $this->assertTrue($text->write(1, 'left-right'));
        $this->assertSame('left-right', $text->lines()[0]['text']);
        $this->assertStringContainsString('<w:r><w:t>left</w:t><w:noBreakHyphen/><w:t>right</w:t></w:r>', $this->saved($text)['word/document.xml']);
        $text->remove(1);
        $this->assertStringNotContainsString('noBreakHyphen', $this->saved($text)['word/document.xml']);
    }

    /** A cell or a title without text has no element for it yet. */
    public function testAnEmptyCellCanBeFilled(): void
    {
        $cell = static fn (string $inside, string $settings = ''): string => '<w:tc>'.$settings.$inside.'</w:tc>';
        $bold = '<w:pPr><w:jc w:val="right"/><w:rPr><w:b/><w:ins w:id="1" w:author="Ada"/></w:rPr></w:pPr>';
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:p/><w:tbl><w:tr>'
            .$cell('<w:p><w:r><w:t>Price</w:t></w:r></w:p>').$cell('<w:p>'.$bold.'<w:bookmarkStart w:id="2" w:name="price"/><w:bookmarkEnd w:id="2"/></w:p>')
            .$cell('<w:p/>', '<w:tcPr><w:vMerge/></w:tcPr>').$cell('<w:p><w:r><w:drawing/></w:r></w:p>').$cell('<w:p/><w:p/>').'</w:tr></w:tbl>'));

        $this->assertSame([['Price', 1], ['', 1]], array_map(static fn (array $line): array => [$line['text'], $line['row']], \array_slice($text->lines(), 0, 2)), 'No empty line, hidden cell or picture.');
        $this->assertSame('Marlene Boats, 1200 EUR', $text->lines()[2]['text']);
        $this->assertStringStartsWith("Price\nMarlene", $text->plain());

        $this->assertFalse($text->write($text->lines()[1]['number'], "12\t00"));
        $this->assertTrue($text->write($text->lines()[1]['number'], '1200 EUR'));
        $this->assertSame('1200 EUR', $text->lines()[1]['text']);
        $this->assertStringContainsString('<w:p>'.$bold.'<w:bookmarkStart w:id="2" w:name="price"/><w:r><w:rPr><w:b/></w:rPr><w:t>1200 EUR</w:t></w:r><w:bookmarkEnd w:id="2"/></w:p>', $this->saved($text)['word/document.xml']);
    }

    public function testAnEmptyTitleCanBeFilled(): void
    {
        $shape = static fn (string $part, string $paragraph): string => '<p:sp><p:nvSpPr><p:nvPr>'.$part.'</p:nvPr></p:nvSpPr><p:txBody><a:bodyPr/><a:lstStyle/>'.$paragraph.'</p:txBody></p:sp>';
        $end = '<a:p><a:pPr algn="ctr"/><a:endParaRPr lang="de-DE" sz="3200" b="1"><a:latin typeface="Georgia"/></a:endParaRPr></a:p>';
        $cell = static fn (string $merged): string => '<a:tc'.$merged.'><a:txBody><a:bodyPr/><a:p/></a:txBody></a:tc>';
        $text = $this->open(OfficeFileFixture::slides($this->dir, $shape('<p:ph type="title"/>', $end).$shape('<p:ph type="sldNum"/>', '<a:p/>').$shape('', '<a:p/>')
            .'<p:graphicFrame><a:tbl><a:tr>'.$cell('').$cell(' hMerge="1"').'</a:tr></a:tbl></p:graphicFrame>'));

        $empty = array_values(array_filter($text->lines(), static fn (array $line): bool => '' === $line['text']));
        $this->assertSame([['Slide 2', 'title', 0], ['Slide 2', '', 1]], array_map(static fn (array $line): array => [$line['area'], $line['look'], $line['row']], $empty));
        $this->assertTrue($text->write($empty[0]['number'], 'Preise'));
        $this->assertTrue($text->write($empty[1]['number'], 'Boot'));
        $slide = $this->saved($text)['ppt/slides/slide1.xml'];
        $this->assertStringContainsString('<a:p><a:pPr algn="ctr"/><a:r><a:rPr lang="de-DE" sz="3200" b="1"><a:latin typeface="Georgia"/></a:rPr><a:t>Preise</a:t></a:r><a:endParaRPr lang="de-DE"', $slide);
        $this->assertStringContainsString('<a:tc><a:txBody><a:bodyPr/><a:p><a:r><a:t>Boot</a:t></a:r></a:p></a:txBody></a:tc>', $slide);
    }

    public function testAParagraphBetweenTwoFieldsIsNotRemoved(): void
    {
        $mark = static fn (string $type): string => '<w:r><w:fldChar w:fldCharType="'.$type.'"/></w:r>';
        $say = static fn (string $text): string => '<w:r><w:t>'.$text.'</w:t></w:r>';
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:p>'.$mark('begin').'<w:r><w:instrText>TOC</w:instrText></w:r></w:p>'
            .'<w:p>'.$mark('separate').$say('Contents').'</w:p>'
            .'<w:p>'.$say('Last entry').$mark('end').$mark('begin').'<w:r><w:instrText>TOC</w:instrText></w:r>'.$mark('separate').$say('First figure').'</w:p>'
            .'<w:p>'.$say('Last figure').$mark('end').'</w:p>'
            .'<w:p>'.$mark('begin').$mark('separate').$say('Whole').$mark('end').'</w:p>'));

        foreach (['Contents', 'Last entryFirst figure', 'Last figure'] as $line) {
            $this->assertFalse($text->remove($this->numberOf($text, $line)), $line);
        }
        $this->assertTrue($text->remove($this->numberOf($text, 'Whole')));
    }

    public function testOneEndOfAFieldIsNotRemoved(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> TOC </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>Contents</w:t></w:r></w:p><w:p><w:r><w:t>Offer 1</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r></w:p>'));

        $before = $this->saved($text)['word/document.xml'];
        $this->assertFalse($text->remove(1));
        $this->assertSame(['Contents', 'Offer 1'], \array_slice(array_column($text->lines(), 'text'), 0, 2));
        $this->assertSame($before, $this->saved($text)['word/document.xml'], 'What is refused does not touch the file.');
    }

    /** What a tracked change took out is not text of the document any more. */
    public function testTrackedChangesAreReadAsTheDocumentStands(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:p><w:r><w:t xml:space="preserve">It costs </w:t></w:r><w:del w:id="1" w:author="Ada"><w:r><w:delText>100</w:delText></w:r></w:del><w:ins w:id="2" w:author="Ada"><w:r><w:t>120</w:t></w:r></w:ins></w:p>'));

        $this->assertSame('It costs 120', $text->lines()[0]['text']);
        $text->replace('costs 120', 'costs 130');
        $body = $this->saved($text)['word/document.xml'];
        $this->assertStringContainsString('<w:delText>100</w:delText>', $body);
        $this->assertStringContainsString('<w:t>130</w:t>', $body);
    }

    /** The place a text was moved away from, or a line that was deleted whole: nothing can be written there. */
    #[TestWith(['moveFrom', 'moveTo'])]
    #[TestWith(['del', 'ins'])]
    public function testALineThatIsGoneHasNoNumber(string $gone, string $new): void
    {
        $line = static fn (string $mark, string $tag): string => '<w:p><w:pPr><w:rPr><w:'.$mark.' w:id="1" w:author="Ada"/></w:rPr></w:pPr><w:'.$mark.' w:id="2" w:author="Ada"><w:r><w:'.$tag.'>Paid in May.</w:'.$tag.'></w:r></w:'.$mark.'></w:p>';
        $old = $line($gone, 'del' === $gone ? 'delText' : 't');
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:tbl><w:tr><w:tc>'.$old.$line($new, 't').'</w:tc></w:tr></w:tbl>'));

        $this->assertSame([1 => 'Paid in May.'], \array_slice(array_column($text->lines(), 'text', 'number'), 0, 1, true));
        $text->replace('May', 'June');
        $this->assertStringContainsString($old, $this->saved($text)['word/document.xml']);
    }

    public function testARowOrCellThatWasTakenOutIsNotRead(): void
    {
        $cell = static fn (string $text, string $settings = ''): string => '<w:tc>'.$settings.'<w:p><w:r><w:t>'.$text.'</w:t></w:r></w:p></w:tc>';
        $taken = '<w:tr><w:trPr><w:del w:id="1" w:author="Ada"/></w:trPr>'.$cell('Boat').$cell('900 EUR').'</w:tr>';
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:tbl>'.$taken.'<w:tr><w:trPr><w:ins w:id="2" w:author="Ada"/></w:trPr>'.$cell('Boat').$cell('950 EUR')
            .$cell('Old', '<w:tcPr><w:cellDel w:id="3" w:author="Ada"/></w:tcPr>').'</w:tr></w:tbl>'));

        $this->assertSame(['Boat', '950 EUR', 'Marlene Boats, 1200 EUR', 'Without delivery.'], array_column($text->lines(), 'text'));
        $text->replace('Boat', 'Ship');
        $this->assertStringContainsString($taken, $this->saved($text)['word/document.xml']);
    }

    /** @param string $folder each program calls the slides in its own way */
    #[TestWith(['slides/'])]
    #[TestWith(['./slides/'])]
    #[TestWith(['/ppt/slides/'])]
    #[TestWith(['../ppt/./slideLayouts/../slides/'])]
    public function testTheSlidesComeInTheOrderTheyAreShownAndKeepTheirSize(string $folder): void
    {
        $path = OfficeFileFixture::slides($this->dir, folder: $folder);
        $before = $this->parts($path);
        $text = $this->open($path);

        $this->assertSame([
            ['Slide 1', 'title', 'Spring boats'],
            ['Slide 1', 'body', 'Three new models'],
            ['Slide 2', 'title', 'Prices'],
        ], array_map(static fn (array $line): array => [$line['area'], $line['look'], $line['text']], $text->lines()));
        $this->assertSame('pptx', $text->format());
        $text->write($this->numberOf($text, 'Spring boats'), 'Summer boats');
        $text->add($this->numberOf($text, 'Three new models'), OfficeText::AFTER, ['From April on'], $this->numberOf($text, 'Three new models'));
        $after = $this->saved($text);

        $this->assertSame($before['ppt/slides/slide1.xml'], $after['ppt/slides/slide1.xml'], 'The second slide was not touched.');
        $this->assertStringContainsString('<a:r><a:rPr lang="en-US" sz="3200" b="1"/><a:t>Summer boats</a:t></a:r>', $after['ppt/slides/slide2.xml']);
        $line = static fn (string $text): string => '<a:p><a:pPr lvl="1"/><a:r><a:rPr lang="en-US" sz="1800"/><a:t>'.$text.'</a:t></a:r></a:p>';
        $this->assertStringContainsString($line('Three new models').$line('From April on'), $after['ppt/slides/slide2.xml'], 'The one it looks like keeps its look.');
    }

    public function testAnotherKindOfFileIsNotOpened(): void
    {
        file_put_contents($this->dir.'/plain.docx', 'no zip');
        $this->assertNull(OfficeText::open($this->dir.'/plain.docx'));
        $this->assertNull(OfficeText::open($this->dir.'/missing.docx'));
        $this->assertNull(OfficeText::open(OfficeFileFixture::archive($this->dir.'/sheet.xlsx', ['[Content_Types].xml' => '<Types/>', 'xl/workbook.xml' => '<workbook/>'])));
        $this->assertNull(OfficeText::open(OfficeFileFixture::word($this->dir, '<w:p/>', prolog: '<!DOCTYPE x [<!ENTITY a "b">]>')), 'Office never writes one.');
        $this->assertNull(OfficeText::open(OfficeFileFixture::word($this->dir, '<w:p>')));
    }

    private function open(string $path): OfficeText
    {
        $text = OfficeText::open($path);
        $this->assertNotNull($text);

        return $text;
    }

    private function numberOf(OfficeText $text, string $line): int
    {
        $numbers = array_column(array_filter($text->lines(), static fn (array $one): bool => $line === $one['text']), 'number');
        $this->assertCount(1, $numbers);

        return $numbers[0];
    }

    private function line(OfficeText $text, int $number): string
    {
        return array_column($text->lines(), 'text', 'number')[$number];
    }

    /** @return array<string, string> */
    private function saved(OfficeText $text): array
    {
        $text->saveAs($this->dir.'/copy.docx');

        return $this->parts($this->dir.'/copy.docx');
    }

    /** @return array<string, string> name of each part => its bytes */
    private function parts(string $path): array
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $parts = [];
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $parts[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
        }
        $zip->close();
        ksort($parts);

        return $parts;
    }
}
