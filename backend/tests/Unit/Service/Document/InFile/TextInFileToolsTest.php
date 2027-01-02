<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\InFile;

use App\Service\Document\DocumentKind;
use App\Service\Document\InFile\OfficeText;
use App\Service\Document\Model\WordModel;
use App\Service\Document\Tool\AddParagraphsTool;
use App\Service\Document\Tool\DocumentSession;
use App\Service\Document\Tool\DocumentToolResult;
use App\Service\Document\Tool\ReadParagraphsTool;
use App\Service\Document\Tool\RebuildDocumentTool;
use App\Service\Document\Tool\RemoveParagraphsTool;
use App\Service\Document\Tool\ReplaceTextTool;
use App\Service\Document\Tool\TextInFileTool;
use App\Service\Document\Tool\WriteParagraphsTool;
use App\Service\Tool\Execution\ToolLimits;
use App\Tests\Support\OfficeFileFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class TextInFileToolsTest extends TestCase
{
    private string $dir;
    private DocumentSession $session;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/text-tools-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->open(OfficeFileFixture::word($this->dir));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /**
     * A change that did not happen has to come back as an error, or the model
     * tells the person that it is done.
     *
     * @param array<string, mixed> $input
     */
    #[DataProvider('refusals')]
    public function testWhatCannotBeDoneIsSaidAndChangesNothing(TextInFileTool $tool, array $input, string $reason): void
    {
        $before = $this->text()->plain();
        $result = $tool->execute($this->session, $input);

        self::assertTrue($result->isError);
        self::assertFalse($result->mutates);
        self::assertStringContainsString($reason, $result->message);
        self::assertSame($before, $this->text()->plain());
    }

    /** @return iterable<string, array{TextInFileTool, array<string, mixed>, string}> */
    public static function refusals(): iterable
    {
        yield 'text that is not there' => [new ReplaceTextTool(), ['search' => '999', 'replace' => '1'], 'not in the file'];
        yield 'a number nobody has' => [new AddParagraphsTool(), ['paragraph' => 99, 'texts' => ['x'], 'like' => 1, 'place' => 'after'], 'no paragraph with that number'];
        yield 'nothing to search' => [new ReplaceTextTool(), ['replace' => '1'], 'both needed'];
        yield 'two lines' => [new ReplaceTextTool(), ['search' => '1200', 'replace' => "1\n2"], 'no line break'];
        yield 'no new text' => [new WriteParagraphsTool(), ['paragraphs' => [['number' => 1, 'text' => ' ']]], 'no text'];
        yield 'no entries' => [new WriteParagraphsTool(), ['paragraphs' => 'x'], 'needs 1 to'];
        yield 'nothing to add' => [new AddParagraphsTool(), ['paragraph' => 1, 'texts' => [' ']], 'needs 1 to'];
        yield 'below no table' => [new AddParagraphsTool(), ['paragraph' => 1, 'texts' => ['x'], 'place' => 'after_table'], 'in no table'];
        yield 'an unknown place' => [new AddParagraphsTool(), ['paragraph' => 1, 'texts' => ['x'], 'place' => 'above'], 'one of'];
        yield 'a table written as text' => [new AddParagraphsTool(), ['paragraph' => 1, 'texts' => ['| Month | Price |', 'May | 100'], 'like' => 1, 'place' => 'after'], 'needs rebuild_document'];
        yield 'one unknown number of two' => [new RemoveParagraphsTool(), ['paragraphs' => [1, 99]], 'Nothing was changed'];
    }

    public function testEachToolSaysWhatItDid(): void
    {
        self::assertStringStartsWith('Replaced "1200 EUR" with "1350 EUR" in 4 places'."\nIt reads now:\nBody [2]: The price is 1350 EUR, paid in May.\nBody [4]: 1350 EUR\n", $this->ok(new ReplaceTextTool(), ['search' => '1200 EUR', 'replace' => '1350 EUR']));
        self::assertSame('3 paragraphs written.', $this->ok(new WriteParagraphsTool(), ['paragraphs' => [['number' => 1, 'text' => 'Angebot'], ['number' => '3', 'text' => "Boot\n"], ['number' => 4, 'text' => '1400 EUR']]]));
        self::assertStringContainsString('1 paragraph written. Not changed, no such paragraph or no text (remove_paragraphs takes one out): 99.', $this->ok(new WriteParagraphsTool(), ['paragraphs' => [['number' => 1, 'text' => 'Unser Angebot'], ['number' => 99, 'text' => 'x']]]));
        self::assertMatchesRegularExpression('/^Added 2 paragraphs, number (\d+), (\d+)\nIt reads now:\nBody \[2\]: The price is 1350 EUR, paid in May\.\nBody \[\1\]: Erster Punkt\nBody \[\2\]: Zweiter Punkt$/', $this->ok(new AddParagraphsTool(), ['paragraph' => 2, 'texts' => ["Erster Punkt\nZweiter Punkt"], 'like' => 2, 'place' => 'after']));
        self::assertSame('Removed 2 paragraphs.', $this->ok(new RemoveParagraphsTool(), ['paragraphs' => [5, 6, 6]]));
        self::assertSame(['Unser Angebot', 'The price is 1350 EUR, paid in May.', 'Erster Punkt', 'Zweiter Punkt', 'Boot', '1400 EUR', '', '', 'Box: 1350 EUR'], \array_slice(array_column($this->text()->lines(), 'text'), 0, 9));
        self::assertStringContainsString("\n[5, empty] | [6, empty]\n[8] Box", (new ReadParagraphsTool())->execute($this->session, ['from' => 0])->message, 'The cells stay and can be filled again.');
    }

    /** Asked to add a price "after Oars", a model puts it below the word, into the same cell. */
    public function testTextBesideAnEmptyCellIsCalledInQuestion(): void
    {
        $cell = static fn (string $text): string => '<w:tc><w:p>'.('' === $text ? '' : '<w:r><w:t>'.$text.'</w:t></w:r>').'</w:p></w:tc>';
        $this->open(OfficeFileFixture::word($this->dir, '<w:tbl><w:tr>'.$cell('Boat').$cell('1200 EUR').'</w:tr><w:tr>'.$cell('Oars').$cell('').'</w:tr></w:tbl>'));
        $add = ['texts' => ['40 EUR'], 'like' => 2, 'place' => 'after'];

        self::assertStringNotContainsString('empty cell', $this->ok(new AddParagraphsTool(), ['paragraph' => 1, ...$add]));
        self::assertMatchesRegularExpression('/This stands in the same cell as \[3\], and the row has an empty cell: \[4\]\. .* remove_paragraphs \((\d+)\)/', $this->ok(new AddParagraphsTool(), ['paragraph' => 3, ...$add]));
        self::assertStringNotContainsString('empty cell', $this->ok(new AddParagraphsTool(), ['paragraph' => 3, ...$add, 'place' => 'after_table']));
    }

    /** They belong to the file, and a model leaves them out or adds one. */
    public function testLineBreaksAroundTheWordsStay(): void
    {
        $this->open(OfficeFileFixture::word($this->dir, '<w:p><w:r><w:br/><w:t>Hello</w:t><w:br/><w:br/></w:r></w:p><w:p><w:r><w:t>World</w:t></w:r></w:p>'));
        foreach (['Hallo', "\nHallo Ada\n", "Hallo Ada\n\n\n"] as $new) {
            $this->ok(new WriteParagraphsTool(), ['paragraphs' => [['number' => 1, 'text' => $new]]]);
            self::assertSame("\n".trim($new)."\n\n", $this->text()->text(1));
        }
        $this->ok(new WriteParagraphsTool(), ['paragraphs' => [['number' => 2, 'text' => "Welt\n"]]]);
        self::assertSame('Welt', $this->text()->text(2));
    }

    public function testABarInOneLineIsNoTable(): void
    {
        $this->ok(new AddParagraphsTool(), ['paragraph' => 1, 'texts' => ['Phone 0211 1 | mail@example.com', 'Monday to Friday'], 'like' => 1, 'place' => 'after']);

        self::assertStringContainsString('Phone 0211 1 | mail@example.com', $this->text()->plain());
    }

    public function testALongFileIsReadInParts(): void
    {
        $this->open(OfficeFileFixture::word($this->dir, str_repeat('<w:p><w:r><w:t>'.str_repeat('word ', 40).'</w:t></w:r></w:p>', 120)));
        $tool = new ReadParagraphsTool();
        $seen = '';
        $from = 0;
        for ($part = 0; $part < 5; ++$part) {
            $shown = $tool->execute($this->session, ['from' => $from]);
            self::assertFalse($shown->mutates);
            self::assertSame($shown->message, ToolLimits::clamp($shown->message), 'The end with the next number is not cut off.');
            $seen .= $shown->message;
            if (1 !== preg_match('/read_paragraphs from (\d+)/', $shown->message, $next)) {
                break;
            }
            $from = (int) $next[1];
        }

        self::assertGreaterThan(1, $part);
        foreach (range(1, 120) as $number) {
            self::assertSame(1, substr_count($seen, "[{$number}] "));
        }
        self::assertStringContainsString('## Header', $seen);
        self::assertSame('(no more text)', $tool->execute($this->session, ['from' => 5000])->message);
    }

    /** All of it can be read, and none of it is lost by writing back the piece that was shown. */
    public function testAParagraphLongerThanOneAnswerIsReadInPieces(): void
    {
        $this->open(OfficeFileFixture::word($this->dir, '<w:p><w:r><w:t>'.str_repeat('word ', 4_000).'end</w:t></w:r></w:p>'));
        $seen = '';
        foreach ([0, 1, 2] as $from) {
            $shown = (new ReadParagraphsTool())->execute($this->session, ['from' => $from])->message;
            self::assertSame($shown, ToolLimits::clamp($shown));
            self::assertStringContainsString(sprintf('[1, piece %d of 3, change it with replace_text] ', $from + 1), $shown);
            $seen .= $shown;
        }
        self::assertSame(4_000, substr_count($seen, 'word'));
        self::assertStringContainsString(' end', $seen);

        $refused = (new WriteParagraphsTool())->execute($this->session, ['paragraphs' => [['number' => 1, 'text' => 'short']]]);
        self::assertTrue($refused->isError);
        self::assertStringContainsString('too long to be written anew as a whole: 1. Use replace_text', $refused->message);
    }

    /** Beside the table on a slide there is no place for a paragraph. */
    public function testBelowATableOfASlideNeedsARebuild(): void
    {
        $this->open(OfficeFileFixture::slides($this->dir));
        $refused = (new AddParagraphsTool())->execute($this->session, ['paragraph' => 1, 'texts' => ['x'], 'like' => 1, 'place' => 'after_table']);

        self::assertTrue($refused->isError);
        self::assertStringContainsString('rebuild_document', $refused->message);
    }

    public function testRebuildingIsAWishAndNoChange(): void
    {
        $result = (new RebuildDocumentTool())->execute($this->session, ['why' => 'a new table']);

        self::assertTrue($this->session->needsRebuild);
        self::assertFalse($result->mutates);
    }

    public function testTheToolsAreForAFileOpenAsText(): void
    {
        $model = new DocumentSession(new WordModel([]));
        foreach ([new ReplaceTextTool(), new WriteParagraphsTool(), new AddParagraphsTool(), new RemoveParagraphsTool(), new ReadParagraphsTool(), new RebuildDocumentTool()] as $tool) {
            self::assertSame([DocumentKind::TEXT_IN_FILE], $tool->appliesTo());
            self::assertTrue($tool->execute($model, ['search' => 'a', 'replace' => 'b'])->isError);
            $function = $tool->declaration()['function'];
            self::assertSame($tool->name(), $function['name']);
            self::assertSame(array_keys($function['parameters']['properties']), $function['parameters']['required'], 'For one it may leave out, a model sends null, and Groq refuses the answer.');
        }
    }

    private function open(string $path): void
    {
        $text = OfficeText::open($path);
        self::assertNotNull($text);
        $this->session = DocumentSession::inFile($text, 7, 'offer.docx');
    }

    private function text(): OfficeText
    {
        self::assertNotNull($this->session->text);

        return $this->session->text;
    }

    /** @param array<string, mixed> $input */
    private function ok(TextInFileTool $tool, array $input): string
    {
        $result = $tool->execute($this->session, $input);
        self::assertInstanceOf(DocumentToolResult::class, $result);
        self::assertTrue($result->ok && $result->mutates, $result->message);

        return $result->message;
    }
}
