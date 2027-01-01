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
        $this->assertStringContainsString('<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Our terms</w:t></w:r></w:p>', $this->saved($text)['word/document.xml']);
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

    public function testOneEndOfAFieldIsNotRemoved(): void
    {
        $text = $this->open(OfficeFileFixture::word($this->dir, '<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> TOC </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>Contents</w:t></w:r></w:p><w:p><w:r><w:t>Offer 1</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r></w:p>'));

        $this->assertFalse($text->remove(1));
        $this->assertSame(['Contents', 'Offer 1'], \array_slice(array_column($text->lines(), 'text'), 0, 2));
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

    public function testTheSlidesComeInTheOrderTheyAreShownAndKeepTheirSize(): void
    {
        $path = OfficeFileFixture::slides($this->dir);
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
        $this->assertStringContainsString('<a:p><a:pPr lvl="1"/><a:r><a:rPr lang="en-US" sz="1800"/><a:t>From April on</a:t></a:r></a:p>', $after['ppt/slides/slide2.xml']);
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
