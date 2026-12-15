<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Tool;

use App\Service\Document\Model\WordBlock;
use App\Service\Document\Model\WordModel;
use App\Service\Document\Render\DocxRenderer;
use App\Service\Document\Tool\DocumentSession;
use App\Service\Document\Tool\InsertBlockTool;
use App\Service\Document\Tool\ReplaceBlockTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WordToolsTest extends TestCase
{
    /**
     * The writer drew no table or lost a part of it, while the model was told
     * that the block was added.
     *
     * @param array<string, mixed> $input
     */
    #[DataProvider('tablesThatLoseContent')]
    public function testATableWithoutUsableRowsIsAnErrorThatShowsTheForm(array $input): void
    {
        $session = DocumentSession::empty('docx');

        $result = (new InsertBlockTool())->execute($session, ['type' => 'table', ...$input]);

        self::assertFalse($result->ok);
        self::assertFalse($result->mutates);
        self::assertStringContainsString('[["Item","Price"],["Consulting","800"]]', $result->message);
        self::assertSame([], $session->word()?->blocks);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function tablesThatLoseContent(): iterable
    {
        yield 'no rows at all' => [[]];
        yield 'an empty list' => [['rows' => []]];
        yield 'rows as text' => [['rows' => 'Consulting | 800']];
        yield 'a row that is text' => [['rows' => [['Item', 'Price'], 'Consulting | 800']]];
        yield 'only rows without cells' => [['rows' => [[], []]]];
        yield 'a cell that is a list' => [['rows' => [[['Consulting'], '800']]]];
    }

    public function testATableKeepsItsRowsAsText(): void
    {
        $session = DocumentSession::empty('docx');

        $result = (new InsertBlockTool())->execute($session, ['type' => 'table', 'rows' => [['Item', 'Price'], ['Consulting', 800], ['Training', null]]]);

        self::assertTrue($result->ok);
        self::assertSame([['Item', 'Price'], ['Consulting', '800'], ['Training', '']], $session->word()?->blocks[0]->payload['rows']);
        self::assertStringContainsString('Consulting', $this->writtenXml($session));
    }

    public function testRowsThatCouldAlwaysBeDrawnStillAre(): void
    {
        $session = DocumentSession::empty('docx');

        self::assertTrue((new InsertBlockTool())->execute($session, ['type' => 'table', 'rows' => [['item' => 'Consulting', 'price' => '800'], []]])->ok);
        self::assertTrue((new InsertBlockTool())->execute($session, ['type' => 'table', 'rows' => [['Name', 'Signature'], ['', '']]])->ok);

        self::assertSame([['Consulting', '800']], $session->word()?->blocks[0]->payload['rows']);
        self::assertSame([['Name', 'Signature'], ['', '']], $session->word()->blocks[1]->payload['rows']);
    }

    /**
     * Models sent the block empty and filled it in a later round, until the
     * rounds ran out and the rest of the document was missing.
     */
    #[DataProvider('textBlocks')]
    public function testABlockSentWithoutItsTextIsAnError(string $type): void
    {
        $session = DocumentSession::empty('docx');

        $result = (new InsertBlockTool())->execute($session, ['type' => $type, 'level' => 1, 'rows' => []]);

        self::assertFalse($result->ok);
        self::assertStringContainsString('"text"', $result->message);
        self::assertSame([], $session->word()?->blocks);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textBlocks(): iterable
    {
        yield 'heading' => ['heading'];
        yield 'paragraph' => ['paragraph'];
    }

    public function testAHeadingWithAnEmptyTextIsAnError(): void
    {
        self::assertFalse((new InsertBlockTool())->execute(DocumentSession::empty('docx'), ['type' => 'heading', 'text' => ' '])->ok);
    }

    public function testAnEmptyParagraphOnPurposeStaysABlankLine(): void
    {
        $session = DocumentSession::empty('docx');

        self::assertTrue((new InsertBlockTool())->execute($session, ['type' => 'paragraph', 'text' => ''])->ok);
        self::assertTrue((new InsertBlockTool())->execute($session, ['type' => 'pagebreak'])->ok);
    }

    public function testTheModelLearnsTheIdOfTheBlockItAdded(): void
    {
        $session = DocumentSession::empty('docx');

        $result = (new InsertBlockTool())->execute($session, ['type' => 'heading', 'text' => 'Offer']);

        self::assertStringContainsString((string) $session->word()?->blocks[0]->id, $result->message);
    }

    public function testReplacingATextWithNothingIsAnError(): void
    {
        $word = new WordModel();
        $word->blocks[] = new WordBlock('p1', WordBlock::TYPE_PARAGRAPH, ['text' => 'Old']);

        self::assertFalse((new ReplaceBlockTool())->execute(new DocumentSession($word), ['id' => 'p1'])->ok);
        self::assertSame('Old', $word->blocks[0]->payload['text']);
    }

    public function testReplacingATableWithNothingLeavesItAsItWas(): void
    {
        $word = new WordModel();
        $word->blocks[] = new WordBlock('t1', WordBlock::TYPE_TABLE, ['rows' => [['Item', 'Price'], ['Consulting', '800']]]);
        $session = new DocumentSession($word);

        $emptied = (new ReplaceBlockTool())->execute($session, ['id' => 't1', 'rows' => []]);
        self::assertFalse($emptied->ok);
        self::assertFalse((new ReplaceBlockTool())->execute($session, ['id' => 't1', 'text' => 'Item, Price'])->ok);
        self::assertSame([['Item', 'Price'], ['Consulting', '800']], $word->blocks[0]->payload['rows']);

        $replaced = (new ReplaceBlockTool())->execute($session, ['id' => 't1', 'rows' => [['Item', 'Price'], ['Training', 1200]]]);
        self::assertTrue($replaced->ok);
        self::assertSame([['Item', 'Price'], ['Training', '1200']], $word->blocks[0]->payload['rows']);
    }

    /** A paragraph often comes with `rows: []`, which says nothing about its text. */
    public function testEmptyRowsDoNotStopANewTextForAParagraph(): void
    {
        $word = new WordModel();
        $word->blocks[] = new WordBlock('p1', WordBlock::TYPE_PARAGRAPH, ['text' => 'Old']);

        $result = (new ReplaceBlockTool())->execute(new DocumentSession($word), ['id' => 'p1', 'text' => 'New', 'rows' => []]);

        self::assertTrue($result->ok);
        self::assertSame('New', $word->blocks[0]->payload['text']);
    }

    public function testTheSchemaSaysWhatARowIs(): void
    {
        foreach ([new InsertBlockTool(), new ReplaceBlockTool()] as $tool) {
            $rows = $tool->declaration()['function']['parameters']['properties']['rows'];
            self::assertSame('array', $rows['items']['type']);
            self::assertSame('string', $rows['items']['items']['type']);
        }
    }

    private function writtenXml(DocumentSession $session): string
    {
        $path = sys_get_temp_dir().'/word_tools_'.bin2hex(random_bytes(6)).'.docx';
        $word = $session->word();
        self::assertInstanceOf(WordModel::class, $word);
        try {
            (new DocxRenderer())->render($word, $path);
            $zip = new \ZipArchive();
            self::assertTrue(true === $zip->open($path));
            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();

            return $xml;
        } finally {
            @unlink($path);
        }
    }
}
