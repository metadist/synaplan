<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Widget;

use App\Entity\WidgetSession;
use App\Repository\MessageRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Widget\WidgetSessionListing;
use PHPUnit\Framework\TestCase;

/**
 * One page of a widget's sessions for its owner's inbox (#4146, moved out
 * of the controller).
 */
final class WidgetSessionListingTest extends TestCase
{
    public function testAPageHoldsTheSessionsTheirPreviewsAndWhereItStands(): void
    {
        $withChat = $this->session('sess_0123456789abcdef', 15);
        $withoutChat = $this->session('short-id', null);
        $asked = [];

        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('findSessionsByWidget')->willReturnCallback(static function (string $widgetId, int $limit, int $offset, array $filters) use (&$asked, $withChat, $withoutChat): array {
            $asked = [$widgetId, $limit, $offset, $filters];

            return ['sessions' => [$withChat, $withoutChat], 'total' => 45];
        });
        $sessions->method('countSessionsByMode')->willReturn(['ai' => 40, 'human' => 5]);
        $messages = $this->createMock(MessageRepository::class);
        $messages->expects(self::once())->method('getLastMessageTextForChats')->with([15])
            ->willReturn([15 => ['text' => 'Where is my order?', 'direction' => 'IN', 'provider' => '']]);

        $page = (new WidgetSessionListing($sessions, $messages))->page('wdg_1', 20, 20, ['mode' => 'human']);

        self::assertSame(['wdg_1', 20, 20, ['mode' => 'human']], $asked);
        self::assertSame(['total' => 45, 'limit' => 20, 'offset' => 20, 'hasMore' => true], $page['pagination']);
        self::assertSame(['ai' => 40, 'human' => 5], $page['stats']);
        self::assertCount(2, $page['sessions']);
        self::assertSame('sess_0123456789abcdef', $page['sessions'][0]['sessionId']);
        self::assertSame('sess_012...cdef', $page['sessions'][0]['sessionIdDisplay']);
        self::assertSame(15, $page['sessions'][0]['chatId']);
        self::assertSame('Where is my order?', $page['sessions'][0]['lastMessagePreview']);
        self::assertSame('short-id', $page['sessions'][1]['sessionIdDisplay']);
        self::assertNull($page['sessions'][1]['lastMessagePreview'], 'a session without a chat has nothing to preview');
        self::assertSame(
            ['id', 'sessionId', 'sessionIdDisplay', 'chatId', 'messageCount', 'fileCount', 'mode', 'humanOperatorId', 'lastMessage', 'lastMessagePreview', 'lastHumanActivity', 'created', 'expires', 'isExpired', 'isFavorite', 'country', 'title', 'customFieldValues'],
            array_keys($page['sessions'][0]),
        );
    }

    public function testTheLastPageHasNoMoreAndNoChatAsksForNoMessage(): void
    {
        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('findSessionsByWidget')->willReturn(['sessions' => [$this->session('short-id', null)], 'total' => 21]);
        $sessions->method('countSessionsByMode')->willReturn([]);
        $messages = $this->createMock(MessageRepository::class);
        $messages->expects(self::never())->method('getLastMessageTextForChats');

        $page = (new WidgetSessionListing($sessions, $messages))->page('wdg_1', 20, 20, []);

        self::assertFalse($page['pagination']['hasMore']);
    }

    public function testALongSessionIdIsShownByItsEnds(): void
    {
        self::assertSame('123456789012', WidgetSessionListing::displayId('123456789012'));
        self::assertSame('12345678...0123', WidgetSessionListing::displayId('1234567890123'));
    }

    private function session(string $sessionId, ?int $chatId): WidgetSession
    {
        $session = $this->createStub(WidgetSession::class);
        $session->method('getSessionId')->willReturn($sessionId);
        $session->method('getChatId')->willReturn($chatId);

        return $session;
    }
}
