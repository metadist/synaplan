<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Message;
use App\Entity\WidgetSession;
use App\Repository\MessageRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Chat\ChatTitleService;
use App\Service\Widget\WidgetSessionService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Unit tests guarding the BMESSAGECOUNT data-quality fix:
 *
 * - getOrCreateSession() must not reset the cached counter on expiry resume.
 * - checkSessionLimit() must enforce the visitor quota live from BMESSAGES,
 *   independent of the cached BMESSAGECOUNT.
 * - incrementMessageCount() must advance the counter and refresh lastMessage.
 *
 * If any of these regress, exports / dashboards immediately start lying about
 * conversation lengths again, which is the symptom these tests exist to prevent.
 */
class WidgetSessionServiceTest extends TestCase
{
    /**
     * @param array{
     *   em?: EntityManagerInterface,
     *   sessionRepository?: WidgetSessionRepository,
     *   messageRepository?: MessageRepository,
     * } $overrides
     */
    private function createService(array $overrides = []): WidgetSessionService
    {
        return new WidgetSessionService(
            $overrides['em'] ?? $this->createStub(EntityManagerInterface::class),
            $overrides['sessionRepository'] ?? $this->createStub(WidgetSessionRepository::class),
            $overrides['messageRepository'] ?? $this->createStub(MessageRepository::class),
            $this->createStub(ChatTitleService::class),
            $this->createStub(LoggerInterface::class),
        );
    }

    public function testCheckSessionLimitAllowsFreshSessionWithoutChat(): void
    {
        $session = new WidgetSession();
        $session->setWidgetId('widget-1');
        $session->setSessionId('session-1');
        // No chatId attached → no messages possible → quota wide open. The repository
        // must NOT be queried in this case (early return saves a DB roundtrip on the
        // hot path of every first-message request).

        $messageRepository = $this->createMock(MessageRepository::class);
        $messageRepository->expects($this->never())->method('countByChatId');

        $service = $this->createService(['messageRepository' => $messageRepository]);
        $result = $service->checkSessionLimit($session, 50, 0);

        $this->assertTrue($result['allowed']);
        $this->assertSame(50, $result['remaining']);
        $this->assertNull($result['reason']);
    }

    public function testCheckSessionLimitBlocksWhenLiveVisitorCountReachesLimit(): void
    {
        $session = new WidgetSession();
        $session->setWidgetId('widget-1');
        $session->setSessionId('session-1');
        $session->setChatId(42);

        $messageRepository = $this->createMock(MessageRepository::class);
        $messageRepository->expects($this->once())
            ->method('countByChatId')
            ->with(42, 'IN', $this->isInt(), true)
            ->willReturn(50);

        $service = $this->createService(['messageRepository' => $messageRepository]);
        $result = $service->checkSessionLimit($session, 50, 0);

        $this->assertFalse($result['allowed']);
        $this->assertSame('total_limit_reached', $result['reason']);
        $this->assertSame(0, $result['remaining']);
    }

    public function testCheckSessionLimitIgnoresCachedCounterAndRespectsLiveCount(): void
    {
        $session = new WidgetSession();
        $session->setWidgetId('widget-1');
        $session->setSessionId('session-1');
        $session->setChatId(42);
        // Cached counter inflated by AI/operator/system replies — must NOT consume quota.
        $session->setMessageCount(120);

        $messageRepository = $this->createMock(MessageRepository::class);
        $messageRepository->expects($this->once())
            ->method('countByChatId')
            ->with(42, 'IN', $this->isInt(), true)
            ->willReturn(3);

        $service = $this->createService(['messageRepository' => $messageRepository]);
        $result = $service->checkSessionLimit($session, 50, 0);

        $this->assertTrue($result['allowed'], 'Cached BMESSAGECOUNT must not gate the quota');
        $this->assertSame(47, $result['remaining']);
    }

    public function testCheckSessionLimitWindowsCountToSessionExpiryHours(): void
    {
        $session = new WidgetSession();
        $session->setWidgetId('widget-1');
        $session->setSessionId('session-1');
        $session->setChatId(99);

        $now = time();
        $messageRepository = $this->createMock(MessageRepository::class);
        $messageRepository->expects($this->once())
            ->method('countByChatId')
            ->with(
                99,
                'IN',
                $this->callback(function (int $since) use ($now): bool {
                    $expectedWindow = WidgetSessionService::SESSION_EXPIRY_HOURS * 3600;

                    // Allow ±5s drift for test execution time.
                    return abs(($now - $since) - $expectedWindow) <= 5;
                }),
                true,
            )
            ->willReturn(0);

        $service = $this->createService(['messageRepository' => $messageRepository]);
        $service->checkSessionLimit($session, 50, 0);
    }

    public function testGetOrCreateSessionDoesNotResetCounterOnExpiryResume(): void
    {
        $existingSession = new WidgetSession();
        $existingSession->setWidgetId('widget-1');
        $existingSession->setSessionId('returning-visitor');
        $existingSession->setChatId(7);
        $existingSession->setMessageCount(42); // historical conversation length
        $existingSession->setFileCount(3);
        $existingSession->setExpires(time() - 3600); // expired one hour ago

        $sessionRepository = $this->createStub(WidgetSessionRepository::class);
        $sessionRepository->method('findByWidgetAndSession')->willReturn($existingSession);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('flush');
        $em->expects($this->never())->method('persist');

        $service = $this->createService([
            'em' => $em,
            'sessionRepository' => $sessionRepository,
        ]);

        $result = $service->getOrCreateSession('widget-1', 'returning-visitor');

        $this->assertSame(42, $result->getMessageCount(), 'Counter must survive expiry resume');
        $this->assertSame(3, $result->getFileCount(), 'File count must survive expiry resume');
        $this->assertGreaterThan(time(), $result->getExpires(), 'Expiry must be extended');
    }

    public function testIncrementMessageCountAdvancesCounterAndRefreshesLastMessage(): void
    {
        $session = new WidgetSession();
        $session->setWidgetId('widget-1');
        $session->setSessionId('session-1');
        $session->setMessageCount(5);
        $previousLastMessage = $session->getLastMessage();

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('flush');

        $service = $this->createService(['em' => $em]);
        $service->incrementMessageCount($session);

        $this->assertSame(6, $session->getMessageCount());
        $this->assertGreaterThanOrEqual($previousLastMessage, $session->getLastMessage());
    }

    public function testIncrementMessageCountSkipsFlushWhenCallerOptsOut(): void
    {
        $session = new WidgetSession();
        $session->setWidgetId('widget-1');
        $session->setSessionId('session-1');
        $session->setMessageCount(0);

        // Hot-path callers (e.g. WidgetPublicController::message) batch multiple
        // session-level mutations into a single flush. The service must respect that.
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');

        $service = $this->createService(['em' => $em]);
        $service->incrementMessageCount($session, false);

        $this->assertSame(1, $session->getMessageCount(), 'Counter must still advance');
    }

    /**
     * Drift guard: the live quota window and the export's bulk count skip a
     * failed message, so the cached counter drops with it. Dashboard (cached)
     * and export (from the database) then show the same.
     */
    public function testAFailedVisitorMessageNoLongerCountsForItsSession(): void
    {
        $session = $this->session(7);
        $message = (new Message())->setStatus('processing');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('flush');

        $this->createService(['em' => $em])->failVisitorMessage($session, $message);

        $this->assertSame(Message::STATUS_FAILED, $message->getStatus());
        $this->assertSame(6, $session->getMessageCount());
    }

    /**
     * Two places can fail the same message (the answer failed, then the
     * stream broke while saying so). It was counted once.
     */
    public function testAMessageThatAlreadyFailedIsNotTakenOffTheCountAgain(): void
    {
        $session = $this->session(7);
        $message = (new Message())->setStatus('processing');
        $service = $this->createService();

        $service->failVisitorMessage($session, $message);
        $service->failVisitorMessage($session, $message);

        $this->assertSame(6, $session->getMessageCount());
    }

    public function testTheCountNeverDropsBelowZero(): void
    {
        $session = $this->session(0);

        $this->createService()->failVisitorMessage($session, (new Message())->setStatus('processing'));

        $this->assertSame(0, $session->getMessageCount(), 'Counter floor is zero');
    }

    public function testFailingAVisitorMessageLeavesTheFlushToACallerThatAsksForIt(): void
    {
        $session = $this->session(3);
        // The streaming error handler writes the status and the count in its own flush.
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');

        $this->createService(['em' => $em])->failVisitorMessage($session, (new Message())->setStatus('processing'), false);

        $this->assertSame(2, $session->getMessageCount());
    }

    public function testTheSessionOfAVisitorMessageIsTheLatestOneOfItsChat(): void
    {
        $session = $this->session(1);
        $asked = [];
        $repository = $this->createStub(WidgetSessionRepository::class);
        $repository->method('findOneBy')->willReturnCallback(static function (array $criteria, ?array $orderBy = null) use (&$asked, $session): WidgetSession {
            $asked[] = [$criteria, $orderBy];

            return $session;
        });
        $visitor = (new Message())->setMessageType('WDGT')->setDirection('IN')->setChatId(41);

        $this->assertSame($session, $this->createService(['sessionRepository' => $repository])->sessionOfVisitorMessage($visitor));
        $this->assertSame([[['chatId' => 41], ['id' => 'DESC']]], $asked);
    }

    public function testAMessageTheWidgetDidNotCountHasNoSession(): void
    {
        $repository = $this->createMock(WidgetSessionRepository::class);
        $repository->expects($this->never())->method('findOneBy');
        $service = $this->createService(['sessionRepository' => $repository]);

        $this->assertNull($service->sessionOfVisitorMessage((new Message())->setMessageType('WDGT')->setDirection('OUT')->setChatId(41)), 'an answer or an operator message');
        $this->assertNull($service->sessionOfVisitorMessage((new Message())->setMessageType('WEB')->setDirection('IN')->setChatId(41)), 'a message of another channel');
        $this->assertNull($service->sessionOfVisitorMessage((new Message())->setMessageType('WDGT')->setDirection('IN')), 'a message without a chat');
    }

    private function session(int $messageCount): WidgetSession
    {
        $session = new WidgetSession();
        $session->setWidgetId('widget-1');
        $session->setSessionId('session-1');
        $session->setMessageCount($messageCount);

        return $session;
    }
}
