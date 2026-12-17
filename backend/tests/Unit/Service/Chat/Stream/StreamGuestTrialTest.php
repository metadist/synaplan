<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\GuestSession;
use App\Entity\User;
use App\Service\Chat\GuestSessionService;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamGuestTrial;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamTurnState;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Realtime\SseWriter;
use PHPUnit\Framework\TestCase;

/**
 * A guest's trial message is spent when the turn starts, so a Stop, an error
 * or a dropped connection cannot hand out answers past the limit.
 */
final class StreamGuestTrialTest extends TestCase
{
    public function testAGuestTurnSpendsOneMessageAndReportsTheBalanceAtOnce(): void
    {
        $session = (new GuestSession())->setSessionId('guest-1');
        $guests = $this->createMock(GuestSessionService::class);
        $guests->expects(self::once())->method('attachChat')->with($session, 7);
        $guests->expects(self::once())->method('incrementCount')->with($session);
        $guests->method('getRemainingMessages')->willReturn(3);
        $guests->method('isLimitReached')->willReturn(false);

        $frames = $this->spend($guests, new StreamCaller(new User(), 'en', guestSession: $session));

        self::assertCount(1, $frames);
        self::assertSame('guest_remaining', $frames[0]['status']);
        self::assertSame(3, $frames[0]['remaining']);
        self::assertSame($session->getMaxMessages(), $frames[0]['maxMessages']);
        self::assertFalse($frames[0]['limitReached']);
    }

    public function testAMemberTurnSpendsNothing(): void
    {
        $guests = $this->createMock(GuestSessionService::class);
        $guests->expects(self::never())->method('incrementCount');
        $guests->expects(self::never())->method('attachChat');

        self::assertSame([], $this->spend($guests, new StreamCaller(new User(), 'en')));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function spend(GuestSessionService $guests, StreamCaller $caller): array
    {
        $turn = new StreamTurnRequest(
            caller: $caller,
            chatId: '7',
            trackId: '4242',
            input: new StreamUserInput('Hello'),
            options: new StreamTurnOptions(),
        );
        $state = new StreamTurnState($turn, new PerfTimer(), ['id' => null, 'name' => null, 'provider' => null]);

        ob_start();
        try {
            (new StreamGuestTrial($guests))->spend(new SseWriter(captureMode: true), $turn, $state);
        } finally {
            $raw = (string) ob_get_clean();
        }

        $frames = [];
        foreach (preg_split("/\n\n+/", trim($raw)) ?: [] as $frame) {
            if (str_starts_with($frame, 'data: ')) {
                $frames[] = json_decode(substr($frame, 6), true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $frames;
    }
}
