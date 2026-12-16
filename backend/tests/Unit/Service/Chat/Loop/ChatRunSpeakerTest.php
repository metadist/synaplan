<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunSpeaker;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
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
        $speaker = new ChatRunSpeaker($events, $state);
        foreach ($deltas as $delta) {
            $speaker($delta);
        }
        $speaker->close();
        $streamed = '';
        foreach ($events->replay(self::RUN_ID, 0) as $event) {
            if (ChatRunEvents::TEXT === $event['event']) {
                $streamed .= $event['data']['text'];
            }
        }

        return ['said' => $state->said, 'streamed' => $streamed];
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
