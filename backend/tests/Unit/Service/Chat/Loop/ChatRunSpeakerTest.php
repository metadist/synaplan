<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunSpeaker;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Exception\StreamCancelledException;
use App\Service\Run\RunClaim;
use App\Service\Run\RunKeys;
use App\Service\Run\RunStoreUnavailable;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ChatRunSpeakerTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';

    /**
     * @param list<string> $deltas
     *
     * @return array{said: string, streamed: string}
     */
    private function speak(array $deltas, string $said = ''): array
    {
        $clock = new MockClock('2026-12-16 09:00:00');
        $keys = new MemoryRunKeys($clock);
        $events = new ChatRunEvents($keys);
        $state = new ChatRunState(self::RUN_ID, 1, 2, 3, 'groq', 'gpt-oss-120b', 'en', '', [], 1);
        (new ChatRunStore($keys, $clock))->runs()->open($state);
        $state->said = $said;
        $speaker = new ChatRunSpeaker($events, $state, $this->claim($keys, $clock), 0);
        foreach ($deltas as $delta) {
            $speaker($delta);
        }
        $speaker->close();

        return ['said' => $state->said, 'streamed' => $this->streamed($events)];
    }

    /** The call is being paid for: its text waits until the store answers again. */
    public function testAShortOutageOfTheStoreLosesNoText(): void
    {
        $spoken = $this->speakThroughOutage(['First line.', "\n", 'Second line.', "\n", 'Third line.', "\n"], failing: [1, 2]);

        self::assertSame("First line.\nSecond line.\nThird line.\n", $spoken['said']);
        self::assertSame($spoken['said'], $spoken['streamed']);
    }

    /** Its chat was deleted: a stop, so the call is billed and not counted as a failure of the provider. */
    public function testARunDeletedDuringItsCallStopsTheCall(): void
    {
        $clock = new MockClock('2026-12-16 09:00:00');
        $keys = new MemoryRunKeys($clock);
        $state = new ChatRunState(self::RUN_ID, 1, 2, 3, 'groq', 'gpt-oss-120b', 'en', '', [], 1);
        $runs = (new ChatRunStore($keys, $clock))->runs();
        $runs->open($state);
        $speaker = new ChatRunSpeaker(new ChatRunEvents($keys), $state, $this->claim($keys, $clock), 0);
        $speaker("First line.\n");
        $runs->forget(self::RUN_ID);

        $this->expectException(StreamCancelledException::class);

        $speaker("Second line.\n");
    }

    /** Redis wrote the piece and only its answer was lost: sent again, it stood twice in the chat until a reload. */
    public function testAPieceTheStoreTookWithoutSayingSoIsNotSentAgain(): void
    {
        $clock = new MockClock('2026-12-16 09:00:00');
        $keys = new MemoryRunKeys($clock);
        $events = new ChatRunEvents($keys);
        $state = new ChatRunState(self::RUN_ID, 1, 2, 3, 'groq', 'gpt-oss-120b', 'en', '', [], 1);
        (new ChatRunStore($keys, $clock))->runs()->open($state);
        $events->append(self::RUN_ID, ChatRunEvents::TEXT, ['text' => 'An earlier step. ']);
        $began = $events->append(self::RUN_ID, ChatRunEvents::STEP, ['step' => 2]);
        $speaker = new ChatRunSpeaker($events, $state, $this->claim($keys, $clock), $began);

        $keys->losesAnswerOf = 'appendEvent';
        $speaker("First line.\n");
        $keys->away = true;
        $speaker("Second line.\n");
        $keys->away = false;
        $speaker("Third line.\n");
        $keys->losesAnswerOf = 'appendEvent';
        $speaker("Fourth line.\n");
        $speaker->close();

        $streamed = $this->streamed($events);
        self::assertSame("First line.\nSecond line.\nThird line.\nFourth line.\n", $state->said);
        self::assertSame('An earlier step. '.$state->said, $streamed);
    }

    /** The same words in an earlier step are not the piece that was lost. */
    public function testAPieceTheStoreDidNotTakeIsNotFoundInAnEarlierStep(): void
    {
        $clock = new MockClock('2026-12-16 09:00:00');
        $keys = new MemoryRunKeys($clock);
        $events = new ChatRunEvents($keys);
        $state = new ChatRunState(self::RUN_ID, 1, 2, 3, 'groq', 'gpt-oss-120b', 'en', '', [], 1);
        (new ChatRunStore($keys, $clock))->runs()->open($state);
        $events->append(self::RUN_ID, ChatRunEvents::TEXT, ['text' => "One moment.\n"]);
        $began = $events->append(self::RUN_ID, ChatRunEvents::STEP, ['step' => 2]);
        $speaker = new ChatRunSpeaker($events, $state, $this->claim($keys, $clock), $began);

        $keys->away = true;
        $speaker("One moment.\n");
        $keys->away = false;
        $speaker("Found it.\n");
        $speaker->close();

        self::assertSame("One moment.\nOne moment.\nFound it.\n", $this->streamed($events));
    }

    public function testTheStoredAnswerKeepsALastPieceTheStoreDidNotTake(): void
    {
        $spoken = $this->speakThroughOutage(['First line.', "\n", 'Second line.'], failing: [2]);

        self::assertSame("First line.\nSecond line.", $spoken['said']);
        self::assertSame("First line.\n", $spoken['streamed']);
    }

    /**
     * @param list<string> $deltas
     * @param list<int>    $failing the writes, counted from one, that find no store
     *
     * @return array{said: string, streamed: string}
     */
    private function speakThroughOutage(array $deltas, array $failing): array
    {
        $write = 0;
        $streamed = '';
        $keys = $this->createStub(RunKeys::class);
        $keys->method('appendEvent')->willReturnCallback(static function (string $seq, string $list, string $run, string $body) use (&$write, &$streamed, $failing): int {
            if (\in_array(++$write, $failing, true)) {
                throw new RunStoreUnavailable();
            }
            $streamed .= json_decode($body, true, 512, \JSON_THROW_ON_ERROR)['data']['text'];

            return $write;
        });
        $state = new ChatRunState(self::RUN_ID, 1, 2, 3, 'groq', 'gpt-oss-120b', 'en', '', [], 1);
        $speaker = new ChatRunSpeaker(new ChatRunEvents($keys), $state, $this->claim($keys, new MockClock()), 0);
        foreach ($deltas as $delta) {
            $speaker($delta);
        }
        $speaker->close();

        return ['said' => $state->said, 'streamed' => $streamed];
    }

    /** The text a stream following the run shows. */
    private function streamed(ChatRunEvents $events): string
    {
        $streamed = '';
        foreach ($events->replay(self::RUN_ID, 0) as $event) {
            if (ChatRunEvents::TEXT === $event['event']) {
                $streamed .= $event['data']['text'];
            }
        }

        return $streamed;
    }

    private function claim(RunKeys $keys, MockClock $clock): RunClaim
    {
        return new RunClaim((new ChatRunStore($keys, $clock))->runs(), self::RUN_ID, 1, RunClaim::newToken(), 240_000);
    }

    public function testAnEmptyThinkingBlockIsNeitherShownNorKept(): void
    {
        $spoken = $this->speak(['<think></think>', "\n\nPHP 8.5 is current."]);

        self::assertSame('PHP 8.5 is current.', $spoken['said']);
        self::assertSame($spoken['said'], $spoken['streamed']);
    }

    public function testAThinkingBlockSplitAcrossDeltasIsDropped(): void
    {
        $spoken = $this->speak(['<thi', 'nk>The user wants', ' a version.</th', 'ink>', 'PHP 8.5 ', 'is current.']);

        self::assertSame('PHP 8.5 is current.', $spoken['said']);
        self::assertSame($spoken['said'], $spoken['streamed']);
    }

    public function testAThinkingBlockThatNeverClosesKeepsNothingOfIt(): void
    {
        self::assertSame('', $this->speak(['<think>Still thinking when the call ended'])['said']);
    }

    public function testTextThatOnlyLooksLikeATagStays(): void
    {
        $spoken = $this->speak(['Use a <', 'b> tag or 3 < 4.']);

        self::assertSame('Use a <b> tag or 3 < 4.', $spoken['said']);
    }

    public function testANewStepContinuesBelowWhatTheRunSaidAfterItsThinking(): void
    {
        $spoken = $this->speak(['<think>plan</think>', 'Second part.'], 'First part.');

        self::assertSame("First part.\n\nSecond part.", $spoken['said']);
    }
}
