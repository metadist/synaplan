<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Import;

use App\Service\Document\Import\WordImporter;
use App\Service\Document\Model\WordBlock;
use App\Service\Document\Model\WordModel;
use App\Service\Document\Persist\DocumentTextProjector;
use App\Service\Document\Render\DocxRenderer;
use App\Service\Document\Tool\DocumentSession;
use App\Service\Document\Tool\ReadOutlineTool;
use App\Service\Document\Tool\SetTableCellTool;
use App\Service\Tool\Execution\ToolLimits;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PHPUnit\Framework\TestCase;

/**
 * A change writes the whole file again from what the import kept, so anything
 * the import leaves out is gone from the person's document.
 */
final class WordImporterTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/word-import-'.uniqid().'.docx';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testATableStaysWhereItWasWithEveryCell(): void
    {
        $blocks = $this->imported(static function (Section $section): void {
            $section->addText('Our offer');
            $table = $section->addTable();
            foreach ([['Item', 'Days', 'Price'], ['Consulting', '2', '800']] as $cells) {
                $table->addRow();
                foreach ($cells as $cell) {
                    $table->addCell(2000)->addText($cell);
                }
            }
            $table->addRow();
            $table->addCell(4000, ['gridSpan' => 2])->addText('Total');
            $total = $table->addCell(2000);
            $total->addText('800');
            $total->addText('plus VAT');
            $section->addText('Kind regards');
        });

        self::assertSame(['paragraph', 'table', 'paragraph'], array_column($blocks, 'type'));
        self::assertSame(
            [['Item', 'Days', 'Price'], ['Consulting', '2', '800'], ['Total', '', "800\nplus VAT"]],
            $blocks[1]->payload['rows'],
            'a cell over two columns must not move the next one to the left',
        );
    }

    public function testTheTextOfLinksAndOfAHeadingInPartsStays(): void
    {
        $blocks = $this->imported(static function (Section $section): void {
            $heading = new TextRun();
            $heading->addText('Chapter ');
            $heading->addText('Two', ['italic' => true]);
            $section->addTitle($heading, 2);
            $run = $section->addTextRun();
            $run->addText('See ');
            $run->addLink('https://example.org', 'our website');
            $run->addText(' for more.');
            $section->addPageBreak();
            $section->addText('Next page');
        });

        self::assertSame(
            [['heading', ['text' => 'Chapter Two', 'level' => 2]], ['paragraph', ['text' => 'See our website for more.']], ['pagebreak', []], ['paragraph', ['text' => 'Next page']]],
            array_map(static fn (WordBlock $block): array => [$block->type, $block->payload], $blocks),
        );
    }

    /** Special characters left a file that Word could not open. */
    public function testAWrittenFileReadsBackTheSame(): void
    {
        $model = new WordModel([
            new WordBlock('h', WordBlock::TYPE_HEADING, ['text' => 'Miller & Sons', 'level' => 1]),
            new WordBlock('p', WordBlock::TYPE_PARAGRAPH, ['text' => "a < b & c\nMain Street 1"]),
            new WordBlock('t', WordBlock::TYPE_TABLE, ['rows' => [['Item', 'Price'], ["R&D\nTraining", '<800>']]]),
            new WordBlock('b', WordBlock::TYPE_PAGE_BREAK),
        ]);
        $before = Settings::isOutputEscapingEnabled();
        Settings::setOutputEscapingEnabled(false);
        try {
            (new DocxRenderer())->render($model, $this->path);
            self::assertFalse(Settings::isOutputEscapingEnabled(), 'the setting is shared by the whole process');
        } finally {
            Settings::setOutputEscapingEnabled($before);
        }

        $payloads = static fn (WordModel $word): array => array_map(static fn (WordBlock $block): array => [$block->type, $block->payload], $word->blocks);
        self::assertSame($payloads($model), $payloads((new WordImporter())->import($this->path)['model']));
    }

    /** The text of an imported file was stored escaped. Now that the writer escapes, it would show "&amp;". */
    public function testAVersionStoredBeforeReadsTheSpecialCharactersAsTheyAre(): void
    {
        $blocks = [['id' => 'p', 'type' => 'paragraph', 'payload' => ['text' => 'Miller &amp; Sons']]];
        $text = static fn (array $data): mixed => WordModel::fromArray($data)->blocks[0]->payload['text'];

        self::assertSame('Miller & Sons', $text(['schemaVersion' => 1, 'kind' => 'docx', 'blocks' => $blocks]));
        $now = (new WordModel([new WordBlock('p', WordBlock::TYPE_PARAGRAPH, ['text' => 'Write &amp; in HTML'])]))->toArray();
        self::assertSame('Write &amp; in HTML', $text($now));
    }

    /** The model can only change a cell whose place it was shown. */
    public function testTheOutlineShowsTheRowsThatAChangeNames(): void
    {
        $session = new DocumentSession(new WordModel([
            new WordBlock('t1', WordBlock::TYPE_TABLE, ['rows' => [['Item', 'Price'], ['Training', '1200']]]),
        ]));

        $outline = json_decode((new ReadOutlineTool())->execute($session, [])->message, true);
        self::assertSame("0: Item | Price\n1: Training | 1200", $outline[0]['preview'] ?? null);

        self::assertTrue((new SetTableCellTool())->execute($session, ['id' => 't1', 'row' => 1, 'col' => 1, 'text' => '1500'])->ok);
        self::assertSame(['Training', '1500'], $session->word()?->blocks[0]->payload['rows'][1]);
    }

    /** A result is cut at 12,000 characters. The blocks behind the cut had no id, so they could not be changed. */
    public function testALongDocumentIsShownInParts(): void
    {
        $blocks = [];
        for ($i = 0; $i < 90; ++$i) {
            $blocks[] = new WordBlock('p'.$i, WordBlock::TYPE_PARAGRAPH, ['text' => str_repeat('Text ', 40)]);
        }
        $rows = array_map(static fn (int $row): array => ['Item '.$row, str_repeat('x', 60)], range(0, 299));
        $blocks[] = new WordBlock('t', WordBlock::TYPE_TABLE, ['rows' => $rows]);
        $blocks[] = new WordBlock('last', WordBlock::TYPE_PARAGRAPH, ['text' => 'The end']);
        $session = new DocumentSession(new WordModel($blocks));

        $seen = [];
        $lines = [];
        $input = [];
        for ($part = 0; $part < 20; ++$part) {
            $result = (new ReadOutlineTool())->execute($session, $input)->message;
            self::assertSame($result, ToolLimits::clamp($result), 'nothing is cut off');
            $entries = json_decode($result, true);
            $input = $entries[array_key_last($entries)]['more'] ?? null;
            foreach ($entries as $entry) {
                $seen[$entry['id'] ?? ''] = true;
                if ('t' === ($entry['id'] ?? null)) {
                    array_push($lines, ...explode("\n", $entry['preview']));
                }
            }
            if (null === $input) {
                break;
            }
        }

        unset($seen['']);
        self::assertSame(array_column($blocks, 'id'), array_map(strval(...), array_keys($seen)));
        self::assertSame(array_map(static fn (int $row): string => $row.': Item '.$row.' | '.str_repeat('x', 60), range(0, 299)), $lines);
    }

    /** A long row is shown in short, so it fills no part and hides no block after it. */
    public function testLongRowsDoNotOverflowTheOutline(): void
    {
        $blocks = [];
        for ($i = 0; $i < 50; ++$i) {
            $blocks[] = new WordBlock('p'.$i, WordBlock::TYPE_PARAGRAPH, ['text' => str_repeat('x', 200)]);
        }
        $blocks[] = new WordBlock('wide', WordBlock::TYPE_TABLE, ['rows' => [[str_repeat('a', 2_400)], [str_repeat('b', 20_000)]]]);
        $blocks[] = new WordBlock('last', WordBlock::TYPE_PARAGRAPH, ['text' => 'The end']);
        $session = new DocumentSession(new WordModel($blocks));

        $seen = [];
        $input = [];
        for ($part = 0; $part < 10 && null !== $input; ++$part) {
            $result = (new ReadOutlineTool())->execute($session, $input)->message;
            self::assertSame($result, ToolLimits::clamp($result), 'nothing is cut off');
            $entries = json_decode($result, true);
            $input = $entries[array_key_last($entries)]['more'] ?? null;
            array_push($seen, ...array_filter(array_column($entries, 'id')));
        }

        self::assertSame(array_column($blocks, 'id'), array_values(array_unique($seen)));
    }

    public function testATableWithoutRowsIsProjected(): void
    {
        self::assertSame('', trim((new DocumentTextProjector())->project(new WordModel([new WordBlock('t', WordBlock::TYPE_TABLE, ['rows' => []])]))));
    }

    /** In a later turn the model has only this text of the file. Loose rows came back as paragraphs. */
    public function testTheTextOfTheFileKeepsTheTableATable(): void
    {
        $text = (new DocumentTextProjector())->project(new WordModel([
            new WordBlock('h', WordBlock::TYPE_HEADING, ['text' => 'Offer', 'level' => 1]),
            new WordBlock('t', WordBlock::TYPE_TABLE, ['rows' => [['Item', 'Price'], ["Training\nonline", 'a|b']]]),
        ]));

        self::assertSame("# Offer\n\n| Item | Price |\n| --- | --- |\n| Training online | a\\|b |", $text);
    }

    /**
     * @param callable(Section): void $write
     *
     * @return list<WordBlock>
     */
    private function imported(callable $write): array
    {
        $word = new PhpWord();
        $word->addTitleStyle(2, ['bold' => true]);
        $write($word->addSection());
        IOFactory::createWriter($word, 'Word2007')->save($this->path);

        return (new WordImporter())->import($this->path)['model']->blocks;
    }
}
