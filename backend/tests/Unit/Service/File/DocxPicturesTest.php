<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\AddressedPictures;
use App\Service\File\DocumentGeneratorService;
use App\Service\File\Presentation\PptxRenderer;
use App\Service\File\Presentation\SlideMarkdownParser;
use App\Tests\Support\RecordedHttpStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A model writes the text of a Word document. Building the file opens no
 * address and no file of this server that the text names, and a picture that
 * stays out costs only the picture, not the look of the document.
 */
final class DocxPicturesTest extends TestCase
{
    private const ADDRESS = 'http://pictures.example/logo.png?d=4711';

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/docx-pictures-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        RecordedHttpStream::start(self::png());
    }

    protected function tearDown(): void
    {
        RecordedHttpStream::stop();
        foreach (glob($this->folder.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->folder);
    }

    /** @return iterable<string, array{string}> */
    public static function spellings(): iterable
    {
        yield 'Markdown' => ['![Logo]('.self::ADDRESS.')'];
        yield 'a reference' => ["![Logo][l]\n\n[l]: ".self::ADDRESS];
        yield 'an open tag' => ['<img alt="Logo" src="'.self::ADDRESS.'">'];
        yield 'a tag in a block' => ['<div><img alt="Logo" src="'.self::ADDRESS.'"/></div>'];
        yield 'a tag spelled with entities' => ['<div>&#60;img alt="Logo" src="'.self::ADDRESS.'"/&#62;</div>'];
        yield 'a tag spelled with hex entities' => ['<div>&#x3c;img alt="Logo" src="'.self::ADDRESS.'"/&#x3e;</div>'];
        yield 'under a table of contents' => ["{{TOC}}\n\n# Kapitel\n\n![Logo](".self::ADDRESS.')'];
        yield 'in a table' => ["| a | b |\n|---|---|\n| ![Logo](".self::ADDRESS.') | 2 |'];
    }

    #[DataProvider('spellings')]
    public function testAPictureNobodyVouchesForIsALinkAndIsNotRequested(string $picture): void
    {
        [$document, $links, $media] = $this->word("**Bericht**\n\n".$picture);

        self::assertSame([], RecordedHttpStream::$requested);
        self::assertSame([], $media);
        self::assertStringContainsString('Logo', $document);
        self::assertStringContainsString('pictures.example/logo.png', $links);
        self::assertStringNotContainsString('**', $document, 'the document keeps its look');
    }

    #[DataProvider('spellings')]
    public function testAPictureThatWasLoadedStandsInTheDocument(string $picture): void
    {
        $asked = [];
        $pictures = new AddressedPictures(static function (string $address) use (&$asked): string {
            $asked[] = $address;

            return self::png();
        });
        $before = glob(sys_get_temp_dir().'/word_picture_*') ?: [];

        [$document, , $media] = $this->word("**Bericht**\n\n".$picture, $pictures);

        self::assertSame([self::ADDRESS], $asked);
        self::assertSame([], RecordedHttpStream::$requested, 'the library itself loads nothing');
        self::assertCount(1, $media);
        self::assertStringNotContainsString('**', $document);
        self::assertSame([], array_diff(glob(sys_get_temp_dir().'/word_picture_*') ?: [], $before), 'no copy is left behind');
    }

    public function testAFileOfThisServerIsNeverPutIn(): void
    {
        $path = $this->folder.'/somebody-elses.png';
        file_put_contents($path, self::png());

        foreach ([$path, 'file://'.$path, 'php://filter/resource='.$path] as $source) {
            [$document, $links, $media] = $this->word("**Bericht** ![Ein Bild]({$source}) Ende");

            self::assertSame([], $media, $source);
            self::assertStringContainsString('Ein Bild', $document);
            self::assertStringNotContainsString('somebody-elses', $document.$links, 'a path of the server is not shown either');
            self::assertStringNotContainsString('**', $document);
        }
    }

    public function testALinkedPictureKeepsTheLinkOfTheDocument(): void
    {
        foreach ([[AddressedPictures::none(), 0], [new AddressedPictures(static fn (): string => self::png()), 1]] as [$pictures, $expected]) {
            [$document, $links, $media] = $this->word('[![Logo]('.self::ADDRESS.')](https://example.com/start)', $pictures);

            self::assertCount($expected, $media);
            self::assertStringContainsString('Logo', $document, 'the link has words to click on');
            self::assertStringContainsString('https://example.com/start', $links);
            self::assertStringNotContainsString('pictures.example', $links);
        }
    }

    /** "<Name>" is no tag that closes; one of them used to cost the whole document its look. */
    public function testAPlaceholderInAngleBracketsLeavesTheRestAsItIs(): void
    {
        $pictures = new AddressedPictures(static fn (): string => self::png());
        [$document, , $media] = $this->word("**Sehr** geehrte <Name>,\n\n![Logo](".self::ADDRESS.")\n\n| a | b |\n|---|---|\n| eins<br>zwei | 2 |", $pictures);

        self::assertStringContainsString('geehrte &lt;Name&gt;,', $document);
        self::assertStringNotContainsString('**', $document);
        self::assertStringNotContainsString('&lt;br', $document);
        self::assertStringContainsString('<w:tbl>', $document);
        self::assertCount(1, $media);
    }

    public function testABreakInCodeIsText(): void
    {
        [$document] = $this->word("Dear <Name>,\n\n`a<br>b`");

        self::assertStringContainsString('a&lt;br&gt;b', $document);
    }

    /** They come along with text copied from a PDF, and Word files may not hold them. */
    public function testAControlCharacterLeavesTheRestAsItIs(): void
    {
        $pictures = new AddressedPictures(static fn (): string => self::png());
        [$document, , $media] = $this->word("**Seite**\x0c zwei &#12; drei \u{FFFF}\n\n![Logo](".self::ADDRESS.')', $pictures);

        self::assertStringNotContainsString('**', $document);
        self::assertCount(1, $media);
    }

    /** PhpWord cannot put a picture between the cells of a table and gives up. */
    public function testADocumentThatFallsBackToBareTextSaysThatItsPicturesAreMissing(): void
    {
        $pictures = new AddressedPictures(static fn (): string => self::png());
        [, , $media] = $this->word('{{TOC}}'."\n\n# Eins\n\n".'<table><tr><img src="'.self::ADDRESS.'"/></tr></table>'."\n\n# Zwei\n\n![Logo](https://example.com/b.png)", $pictures);

        self::assertSame([], $media);
        self::assertSame([self::ADDRESS, 'https://example.com/b.png'], $pictures->leftOut());
    }

    public function testAPictureThatStandsInTheTextItselfIsKept(): void
    {
        [, , $media] = $this->word('![Logo](data:image/png;base64,'.base64_encode(self::png()).')');
        self::assertCount(1, $media);

        [$document, , $media] = $this->word('**Bericht** ![Logo](data:image/png;base64,'.base64_encode('no picture').')');
        self::assertSame([], $media);
        self::assertStringNotContainsString('**', $document);
    }

    public function testTextThatOnlyTalksAboutATagStaysText(): void
    {
        [$document] = $this->word('Schreibe `<img src="a.png">` und &lt;b&gt; & mehr: Größe 5 < 6.');

        self::assertStringContainsString('&lt;img src=', $document);
        self::assertStringContainsString('&lt;b&gt; &amp; mehr: Größe 5 &lt; 6.', $document);
    }

    /** @return iterable<string, array{string, float, float}> */
    public static function sizes(): iterable
    {
        yield 'wider than the page' => ['', 600.0, 300.0];
        yield 'a width' => ['width="200"', 200.0, 100.0];
        yield 'a height' => ['height="50px"', 100.0, 50.0];
        yield 'a width beyond the page' => ['width="5000"', 600.0, 300.0];
    }

    #[DataProvider('sizes')]
    public function testAPictureKeepsItsShapeAndFitsThePage(string $asked, float $width, float $height): void
    {
        [$document] = $this->word('<img src="'.self::ADDRESS.'" '.$asked.'>', new AddressedPictures(static fn (): string => self::png(2400, 1200)));

        self::assertSame(1, preg_match('/width:([\d.]+)px; ?height:([\d.]+)px/', $document, $size), $document);
        self::assertSame([$width, $height], [(float) $size[1], (float) $size[2]]);
    }

    /** @return array{string, string, list<string>} the document's text, its links, its pictures */
    private function word(string $markdown, ?AddressedPictures $pictures = null): array
    {
        $path = $this->folder.'/document.docx';
        $logger = new NullLogger();
        (new DocumentGeneratorService($logger, new SlideMarkdownParser(), new PptxRenderer($logger)))->write($markdown, 'docx', $path, [], $pictures);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $media = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            if (str_starts_with($name, 'word/media/')) {
                $media[] = $name;
            }
        }
        $parts = [(string) $zip->getFromName('word/document.xml'), (string) $zip->getFromName('word/_rels/document.xml.rels'), $media];
        $zip->close();

        return $parts;
    }

    private static function png(int $width = 4, int $height = 4): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
