<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Import;

use App\Service\Document\Import\DocxBodyReader;
use App\Service\Document\Model\WordBlock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What Word itself writes and a library-made file does not have.
 */
final class DocxBodyReaderTest extends TestCase
{
    private const NAMESPACES = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:v="urn:schemas-microsoft-com:vml"';
    private const FIELD = '<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText>%s</w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r>%s<w:r><w:fldChar w:fldCharType="end"/></w:r>';

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/docx-body-'.uniqid().'.docx';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    #[DataProvider('paragraphs')]
    public function testTheParagraphSaysWhatWordShows(string $inner, string $shown): void
    {
        self::assertSame([['paragraph', ['text' => $shown]]], $this->read('<w:p>'.$inner.'</w:p>'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function paragraphs(): iterable
    {
        yield 'a field shows its result, not its code' => [self::textRun('See ').sprintf(self::FIELD, 'REF _Ref1 \h', self::textRun('section 3.2')).self::textRun('.'), 'See section 3.2.'];
        yield 'a field inside the code of another' => [sprintf(self::FIELD, 'IF </w:instrText></w:r>'.sprintf(self::FIELD, 'PAGE', self::textRun('7')).'<w:r><w:instrText> = 7', self::textRun('last page')), 'last page'];
        yield 'a short field' => ['<w:fldSimple w:instr="SEQ Table">'.self::textRun('1').'</w:fldSimple>'.self::textRun(': Prices'), '1: Prices'];
        yield 'a footnote is not part of the sentence' => [self::textRun('It grew 5%').'<w:r><w:footnoteReference w:id="2"/></w:r>'.self::textRun(' this year.'), 'It grew 5% this year.'];
        yield 'deleted text stays deleted' => ['<w:del><w:r><w:delText>1200</w:delText></w:r></w:del><w:ins>'.self::textRun('800').'</w:ins>', '800'];
        yield 'a content control' => [self::textRun('Dear ').'<w:sdt><w:sdtPr><w:alias w:val="Name"/></w:sdtPr><w:sdtContent>'.self::textRun('Ms Miller').'</w:sdtContent></w:sdt>', 'Dear Ms Miller'];
        yield 'hidden text' => [self::textRun('Shown').'<w:r><w:rPr><w:vanish/></w:rPr><w:t>hidden</w:t></w:r>', 'Shown'];
        yield 'line break and tab' => ['<w:r><w:t>a</w:t><w:br/><w:t>b</w:t><w:tab/><w:t>c</w:t></w:r>', "a\nb\tc"];
        yield 'special characters' => [self::textRun('R&amp;D &lt; 5'), 'R&D < 5'];
        yield 'where Word once broke the page' => ['<w:r><w:lastRenderedPageBreak/><w:t>Next page</w:t></w:r>', 'Next page'];
    }

    public function testAPageBreakStaysBetweenTheTextsAroundIt(): void
    {
        self::assertSame(
            [['paragraph', ['text' => 'End of one.']], ['pagebreak', []], ['paragraph', ['text' => 'Start of two.']], ['pagebreak', []]],
            $this->read('<w:p>'.self::textRun('End of one.').'<w:r><w:br w:type="page"/></w:r>'.self::textRun('Start of two.').'<w:r><w:br w:type="page"/></w:r></w:p>'),
        );
    }

    public function testHeadingsAreFoundInEveryLanguage(): void
    {
        $styles = '<w:style w:styleId="berschrift2"><w:name w:val="heading 2"/></w:style>'
            .'<w:style w:styleId="Own"><w:name w:val="House heading"/><w:basedOn w:val="berschrift2"/></w:style>'
            .'<w:style w:styleId="Titel"><w:name w:val="Title"/></w:style>'
            .'<w:style w:styleId="Standard"><w:name w:val="Normal"/></w:style>';
        $styled = static fn (string $style, string $text): string => '<w:p><w:pPr><w:pStyle w:val="'.$style.'"/></w:pPr>'.self::textRun($text).'</w:p>';

        self::assertSame(
            [['heading', ['text' => 'Offer', 'level' => 1]], ['heading', ['text' => 'Scope', 'level' => 2]], ['heading', ['text' => 'Price', 'level' => 2]], ['paragraph', ['text' => 'Text']]],
            $this->read($styled('Titel', 'Offer').$styled('berschrift2', 'Scope').$styled('Own', 'Price').$styled('Standard', 'Text'), $styles),
        );
    }

    public function testATableOfContentsIsBuiltAgainAndNotCopied(): void
    {
        $contents = '<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> TOC \o "1-3" </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r>'.self::textRun('Scope 2').'</w:p>'
            .'<w:p>'.self::textRun('Price 3').'</w:p><w:p><w:r><w:fldChar w:fldCharType="end"/></w:r></w:p>';

        self::assertSame([['toc', []], ['paragraph', ['text' => 'After it']]], $this->read('<w:sdt><w:sdtContent>'.$contents.'</w:sdtContent></w:sdt><w:p>'.self::textRun('After it').'</w:p>'));
    }

    public function testATextBoxIsReadOnce(): void
    {
        $box = '<w:txbxContent><w:p>'.self::textRun('In the box').'</w:p></w:txbxContent>';

        self::assertSame(
            [['paragraph', ['text' => 'Beside it']], ['paragraph', ['text' => 'In the box']]],
            $this->read('<w:p>'.self::textRun('Beside it').'<w:r><mc:AlternateContent><mc:Choice><w:drawing>'.$box.'</w:drawing></mc:Choice><mc:Fallback><w:pict>'.$box.'</w:pict></mc:Fallback></mc:AlternateContent></w:r></w:p>'),
        );
    }

    public function testEveryCellStaysInItsColumn(): void
    {
        $cell = static fn (string $content, string $properties = ''): string => '<w:tc><w:tcPr>'.$properties.'</w:tcPr><w:p>'.$content.'</w:p></w:tc>';
        $blocks = $this->read('<w:tbl>'
            .'<w:tr>'.$cell(self::textRun('Item')).'<w:sdt><w:sdtContent>'.$cell(self::textRun('Days')).'</w:sdtContent></w:sdt>'.$cell(self::textRun('Price')).'</w:tr>'
            .'<w:tr><w:trPr><w:gridBefore w:val="1"/></w:trPr>'.$cell(self::textRun('2')).$cell(self::textRun('800')).'</w:tr>'
            .'<w:tr><w:trPr><w:del/></w:trPr>'.$cell(self::textRun('deleted row')).'</w:tr>'
            .'<w:tr>'.$cell(self::textRun('Total'), '<w:gridSpan w:val="2"/>').$cell(sprintf(self::FIELD, '=SUM(ABOVE)', self::textRun('800'))).'</w:tr>'
            .'</w:tbl>');

        self::assertSame([['table', ['rows' => [['Item', 'Days', 'Price'], ['', '2', '800'], ['Total', '', '800']]]]], $blocks);
    }

    public function testACellCannotClaimMoreColumnsThanWordHas(): void
    {
        $blocks = $this->read('<w:tbl><w:tr><w:tc><w:tcPr><w:gridSpan w:val="200000000"/></w:tcPr><w:p>'.self::textRun('wide').'</w:p></w:tc></w:tr></w:tbl>');

        self::assertCount(63, $blocks[0][1]['rows'][0]);
    }

    /** A damaged field must not hide the rest of the file. */
    public function testAFieldWithoutAnEndHidesNothingAfterIt(): void
    {
        $open = '<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText>PAGE</w:instrText></w:r></w:p>';

        self::assertSame([['paragraph', ['text' => 'Still here']]], $this->read($open.'<w:p>'.self::textRun('Still here').'</w:p>'));
    }

    /** A table of contents without its end: its lines come as text, and nothing after it is lost. */
    public function testATableOfContentsWithoutItsEndHidesNothing(): void
    {
        $contents = '<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> TOC \o "1-3" </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r>'.self::textRun('Scope 2').'</w:p>';
        $table = '<w:tbl><w:tr><w:tc><w:p>'.self::textRun('Cell').'</w:p></w:tc></w:tr></w:tbl>';

        self::assertSame(
            [['paragraph', ['text' => 'Scope 2']], ['paragraph', ['text' => 'After it']], ['table', ['rows' => [['Cell']]]]],
            $this->read($contents.'<w:p>'.self::textRun('After it').'</w:p>'.$table),
        );
    }

    public function testAFieldWithoutAnEndInACellHidesNothingAfterIt(): void
    {
        $open = '<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText>PAGE</w:instrText></w:r>';
        $table = '<w:tbl><w:tr><w:tc><w:p>'.self::textRun('One').$open.'</w:p></w:tc><w:tc><w:p>'.self::textRun('Two').'</w:p></w:tc></w:tr></w:tbl>';

        self::assertSame(
            [['table', ['rows' => [['One', 'Two']]]], ['paragraph', ['text' => 'After']]],
            $this->read($table.'<w:p>'.self::textRun('After').'</w:p>'),
        );
    }

    public function testWithoutAStylesPartWordsOwnHeadingIdsCount(): void
    {
        self::assertSame(
            [['heading', ['text' => 'Scope', 'level' => 2]], ['paragraph', ['text' => 'Text']]],
            $this->read('<w:p><w:pPr><w:pStyle w:val="Heading2"/></w:pPr>'.self::textRun('Scope').'</w:p><w:p>'.self::textRun('Text').'</w:p>', null),
        );
    }

    private static function textRun(string $text): string
    {
        return '<w:r><w:t xml:space="preserve">'.$text.'</w:t></w:r>';
    }

    /**
     * @return list<array{string, array<string, mixed>}>
     */
    private function read(string $body, ?string $styles = ''): array
    {
        $zip = new \ZipArchive();
        $zip->open($this->path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document '.self::NAMESPACES.'><w:body>'.$body.'<w:sectPr/></w:body></w:document>');
        if (null !== $styles) {
            $zip->addFromString('word/styles.xml', '<?xml version="1.0"?><w:styles '.self::NAMESPACES.'>'.$styles.'</w:styles>');
        }
        $zip->close();

        return array_map(static fn (WordBlock $block): array => [$block->type, $block->payload], (new DocxBodyReader())->read($this->path));
    }
}
