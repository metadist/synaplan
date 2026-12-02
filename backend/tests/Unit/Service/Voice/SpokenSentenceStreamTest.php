<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Voice;

use App\Service\Voice\SpokenSentenceStream;
use PHPUnit\Framework\TestCase;

final class SpokenSentenceStreamTest extends TestCase
{
    public function testASentenceIsHandedOnAsSoonAsItIsComplete(): void
    {
        [$stream, $said] = $this->stream();

        $stream->push('The capital of France ');
        self::assertSame([], $said->getArrayCopy());

        $stream->push('is Paris. It has about two mil');
        self::assertSame(['The capital of France is Paris.'], $said->getArrayCopy());

        $stream->push("lion inhabitants.\nThe river is the Seine");
        self::assertSame(
            ['The capital of France is Paris.', 'It has about two million inhabitants.'],
            $said->getArrayCopy(),
        );
        self::assertSame(
            'The river is the Seine.',
            $stream->rest("The capital of France is Paris. It has about two million inhabitants.\nThe river is the Seine."),
        );
    }

    public function testShortPiecesAreJoinedWithWhatFollows(): void
    {
        [$stream, $said] = $this->stream();

        $stream->push('1. Open the settings menu. 2. Tap Voice and you are done! ');

        self::assertSame(['1. Open the settings menu.', '2. Tap Voice and you are done!'], $said->getArrayCopy());
    }

    public function testAnEchoedHistoryStampIsNeverSpoken(): void
    {
        [$stream, $said] = $this->stream();

        $stream->push('[20261130');
        $stream->push('101500]: The meeting starts at nine tomorrow. ');

        self::assertSame(['The meeting starts at nine tomorrow.'], $said->getArrayCopy());
        self::assertSame('', $stream->rest('The meeting starts at nine tomorrow.'));
    }

    public function testAShortAnswerIsLeftForTheFinalReply(): void
    {
        [$stream, $said] = $this->stream();

        $stream->push('It is four.');

        self::assertSame([], $said->getArrayCopy());
        self::assertSame('It is four.', $stream->rest(' It is four. '));
    }

    /**
     * The model says a sentence and hands the turn to another handler. That
     * handler's answer is new text and is spoken in full.
     */
    public function testAnAnswerFromAnotherHandlerIsSpokenInFull(): void
    {
        [$stream] = $this->stream();

        $stream->push('I will look that up for you right away. ');

        self::assertSame('The train leaves at noon.', $stream->rest('The train leaves at noon.'));
    }

    /**
     * A second answering call in the same turn continues the stream. Only
     * the sentences of the answer that was kept are cut off the final text.
     */
    public function testOnlySentencesOfTheFinalAnswerAreCutOff(): void
    {
        [$stream] = $this->stream();

        $stream->push('I will look that up for you right away. ');
        $stream->push('The train to Berlin leaves at noon. It arrives at four');

        self::assertSame(
            'It arrives at four.',
            $stream->rest('The train to Berlin leaves at noon. It arrives at four.'),
        );
    }

    /**
     * @return array{0: SpokenSentenceStream, 1: \ArrayObject<int, string>}
     */
    private function stream(): array
    {
        /** @var \ArrayObject<int, string> $said */
        $said = new \ArrayObject();

        return [new SpokenSentenceStream(static function (string $sentence) use ($said): void {
            $said->append($sentence);
        }), $said];
    }

    public function testSourceMarkersOfADocumentAnswerAreNotSaid(): void
    {
        $said = [];
        $stream = new SpokenSentenceStream(static function (string $sentence) use (&$said): void {
            $said[] = $sentence;
        });
        $answer = 'The budget for project Aurora is 48,300 euros [1]. The delivery date is the 14th of March [2, 3].';

        $stream->push('The budget for project Aurora is 48,300 euros [1]. The delivery');

        self::assertSame(['The budget for project Aurora is 48,300 euros.'], $said);
        self::assertSame('The delivery date is the 14th of March.', $stream->rest($answer));
        self::assertSame('Costs 5 [euros] in total.', SpokenSentenceStream::spoken('Costs 5 [euros] in total [4].'));
    }
}
