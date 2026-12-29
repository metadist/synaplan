<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Service\Chat\Stream\ContinuationSeam;
use App\Service\Chat\Stream\StreamChunkRelay;
use App\Service\Media\MediaCancellationStore;
use App\Service\Realtime\SseWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A continued answer read "…themselves intoarranged into crystals": the rest
 * was appended as the model wrote it, and a model does not begin with a
 * space. The answer now gives up its last word, which may be unfinished, and
 * the rest starts at a word boundary.
 */
final class ContinuationSeamTest extends TestCase
{
    /**
     * @param list<string> $chunks
     */
    #[DataProvider('continuations')]
    public function testTheRestJoinsAtAWordBoundary(string $written, array $chunks, string $expected): void
    {
        $seam = new ContinuationSeam($written);

        self::assertSame($written, $seam->kept.$seam->dropped);
        self::assertSame($expected, $seam->kept.self::through($seam, $chunks));
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function continuations(): iterable
    {
        yield 'the answer stopped inside a word' => [
            'They shaped obsidian into blades and arrow',
            ['arrowheads, and traded them.'],
            'They shaped obsidian into blades and arrowheads, and traded them.',
        ];
        yield 'the answer stopped after a whole word' => [
            'Atoms had no time to arrange themselves into',
            ['into a regular', ' lattice.'],
            'Atoms had no time to arrange themselves into a regular lattice.',
        ];
        yield 'the rest writes another word than the one taken off' => [
            'It was mixed with plant ash or',
            ['and natron.'],
            'It was mixed with plant ash and natron.',
        ];
        yield 'the rest arrives in small pieces' => [
            'Stone is strong in compression but weak',
            ['we', 'ak in ten', 'sion.'],
            'Stone is strong in compression but weak in tension.',
        ];
        yield 'dots in front of the rest' => [
            'They shaped obsidian into blades, arr',
            ['...', 'and arrowheads.'],
            'They shaped obsidian into blades, and arrowheads.',
        ];
        yield 'an ellipsis character in front of the rest' => [
            'It first appeared as small beads and ves',
            ['…vessels.'],
            'It first appeared as small beads and vessels.',
        ];
        yield 'the rest repeats the word before the seam' => [
            'It first appeared as small beads and ves',
            ['and vessels.'],
            'It first appeared as small beads and vessels.',
        ];
        yield 'the rest repeats several words' => [
            'Glass was traded over long distances by sea and',
            ['over long distances by sea and by land.'],
            'Glass was traded over long distances by sea and by land.',
        ];
        yield 'the rest repeats the comma the answer ends in' => [
            'They shaped obsidian into blades, arr',
            [', arrowheads and scrapers.'],
            'They shaped obsidian into blades, arrowheads and scrapers.',
        ];
        yield 'a space in front of the rest' => [
            'The mill stood on the hi',
            [' hill.'],
            'The mill stood on the hill.',
        ];
        yield 'the answer ends in a line break and stays whole' => [
            "## Roman glass\n\n",
            ['Glassblowing changed everything.'],
            "## Roman glass\n\nGlassblowing changed everything.",
        ];
        yield 'letters beyond ASCII' => [
            'Die Größe der Glasbläs',
            ['Glasbläserei wuchs.'],
            'Die Größe der Glasbläserei wuchs.',
        ];
        yield 'an answer of one word stays, and its repeat comes off' => [
            'Few',
            ['Few inventions', ' mattered more.'],
            'Few inventions mattered more.',
        ];
        yield 'an answer of one word, and a rest that goes on' => [
            'Few',
            [' inventions mattered more.'],
            'Few inventions mattered more.',
        ];
        yield 'a link is no word and stays' => [
            'See https://example.com/a/very/long/path/that/has/no/space/in/it/at/all',
            ['/index.html for more.'],
            'See https://example.com/a/very/long/path/that/has/no/space/in/it/at/all/index.html for more.',
        ];
        yield 'reasoning alone in front of the last word' => [
            '<think>short</think>Glass',
            ['blowing changed everything.'],
            '<think>short</think>Glassblowing changed everything.',
        ];
        yield 'the rest only shares letters with the end of the answer' => [
            'Then they set out to build a',
            ['and so on.'],
            'Then they set out to build and so on.',
        ];
    }

    public function testAWholeAnswerLosesNoWord(): void
    {
        self::assertSame('', (new ContinuationSeam("A finished line.\n"))->dropped);
        self::assertSame('', (new ContinuationSeam('Few'))->dropped);
        self::assertSame('', (new ContinuationSeam(''))->dropped);
    }

    public function testThePageLearnsTheWhiteSpaceTheAnswerEndsIn(): void
    {
        self::assertSame(' ', (new ContinuationSeam('into blades and arrow'))->space);
        self::assertSame("\n\n", (new ContinuationSeam("A heading\n\n"))->space);
        self::assertSame('', (new ContinuationSeam('Few'))->space);
    }

    public function testTheRequestQuotesTheLastWordsOfWhatStays(): void
    {
        $seam = new ContinuationSeam("First paragraph.\n\nPeople shaped obsidian into blades and traded it over long dist");

        self::assertSame('obsidian into blades and traded it over long', $seam->end());
        self::assertSame('', (new ContinuationSeam(''))->end());
    }

    public function testNothingIsHeldBackOnceTheSeamIsFound(): void
    {
        $seam = new ContinuationSeam('The mill stood on the hi');

        self::assertSame('hill, where', $seam->feed('hill, where'));
        self::assertSame(' the wind', $seam->feed(' the wind'));
        self::assertSame('', $seam->flush());
    }

    public function testARestThatEndsWhileHeldBackIsStillWritten(): void
    {
        $seam = new ContinuationSeam('The mill stood on the hill and');

        self::assertSame('', $seam->feed('on'));
        self::assertSame('on', $seam->flush());
    }

    public function testTheFirstChunkOfAContinuationTellsThePageHowItJoins(): void
    {
        $events = [];
        $sse = $this->createStub(SseWriter::class);
        $sse->method('send')->willReturnCallback(static function (string $status, array $data) use (&$events): void {
            $events[] = [$status, $data];
        });
        $relay = new StreamChunkRelay(
            $sse,
            $this->createStub(MediaCancellationStore::class),
            7,
            '7',
            seam: new ContinuationSeam('into blades and arrow'),
        );

        $relay->onChunk('arrowheads,');
        $relay->onChunk(' and more.');
        $relay->finish();

        self::assertSame([
            ['data', ['chunk' => 'arrowheads,', 'seam' => ['dropped' => 'arrow', 'space' => ' ']]],
            ['data', ['chunk' => ' and more.']],
        ], $events);
        self::assertSame('arrowheads, and more.', $relay->responseText);
    }

    public function testAnOrdinaryTurnSendsNoSeam(): void
    {
        $events = [];
        $sse = $this->createStub(SseWriter::class);
        $sse->method('send')->willReturnCallback(static function (string $status, array $data) use (&$events): void {
            $events[] = [$status, $data];
        });
        $relay = new StreamChunkRelay($sse, $this->createStub(MediaCancellationStore::class), 7, '7');

        $relay->onChunk('Hello');
        $relay->finish();

        self::assertSame([['data', ['chunk' => 'Hello']]], $events);
    }

    /**
     * @param list<string> $chunks
     */
    private static function through(ContinuationSeam $seam, array $chunks): string
    {
        $out = '';
        foreach ($chunks as $chunk) {
            $out .= $seam->feed($chunk);
        }

        return $out.$seam->flush();
    }
}
