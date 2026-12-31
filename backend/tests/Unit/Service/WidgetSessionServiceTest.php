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
     *   titles?: ChatTitleService,
     * } $overrides
     */
    private function createService(array $overrides = []): WidgetSessionService
    {
        return new WidgetSessionService(
            $overrides['em'] ?? $this->createStub(EntityManagerInterface::class),
            $overrides['sessionRepository'] ?? $this->createStub(WidgetSessionRepository::class),
            $overrides['messageRepository'] ?? $this->createStub(MessageRepository::class),
            $overrides['titles'] ?? $this->createStub(ChatTitleService::class),
            $this->createStub(LoggerInterface::class),
        );
    }

    /** The title is made of what was said in the chat, and the model needs a while for it. */
    public function testAChatDeletedWhileItsTitleIsMadeLeavesNoTitle(): void
    {
        foreach ([42 => 'Order 4711', 0 => null] as $chatAfterwards => $title) {
            $session = $this->session(5)->setChatId(42);
            $messages = $this->createStub(MessageRepository::class);
            $messages->method('findChatHistory')->willReturn(array_fill(0, 5, (new Message())->setDirection('IN')->setText('Where is order 4711?')));
            $titles = $this->createStub(ChatTitleService::class);
            $titles->method('generate')->willReturn('Order 4711');
            $em = $this->createStub(EntityManagerInterface::class);
            $em->method('refresh')->willReturnCallback(static function () use ($session, $chatAfterwards): void {
                0 === $chatAfterwards ? $session->forgetContent() : null;
            });

            $this->createService(['em' => $em, 'messageRepository' => $messages, 'titles' => $titles])->generateTitleIfNeeded($session, 7);

            self::assertSame($title, $session->getTitle());
        }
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
     * failed message, so the cached counter drops with it. The database
     * decides both in one statement; the session is read again and no count
     * from memory is flushed.
     */
    public function testAFailedVisitorMessageIsRefundedByOneStatement(): void
    {
        $session = $this->stored($this->session(7), 11);
        $message = $this->stored((new Message())->setStatus('processing'), 501);
        $repository = $this->createMock(WidgetSessionRepository::class);
        $repository->expects($this->once())->method('refundFailedVisitorMessage')->with(11, 501, null)->willReturn(true);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('refresh')->with($session);
        $em->expects($this->never())->method('flush');

        $failed = $this->createService(['em' => $em, 'sessionRepository' => $repository])->failVisitorMessage($session, $message);

        $this->assertTrue($failed);
        $this->assertSame(Message::STATUS_FAILED, $message->getStatus());
        $this->assertSame(7, $session->getMessageCount(), 'the count comes from the row, not from a subtraction in memory');
    }

    /**
     * The request that owns a message and the reaper can fail it at the same
     * moment. The one whose statement changed nothing reads the message
     * again and takes nothing off the count.
     */
    public function testAMessageAnotherWorkerMovedOnIsReadAgainAndLeftAlone(): void
    {
        $session = $this->stored($this->session(7), 11);
        $message = $this->stored((new Message())->setStatus('processing'), 501);
        $repository = $this->createStub(WidgetSessionRepository::class);
        $repository->method('refundFailedVisitorMessage')->willReturn(false);
        $read = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('refresh')->willReturnCallback(static function (object $entity) use (&$read): void {
            $read[] = $entity;
        });

        $failed = $this->createService(['em' => $em, 'sessionRepository' => $repository])->failVisitorMessage($session, $message);

        $this->assertFalse($failed);
        $this->assertSame([$message, $session], $read);
        $this->assertSame('processing', $message->getStatus(), 'the status is whatever the row says, not ours');
    }

    /**
     * Two places can fail the same message in one request (the answer
     * failed, then the stream broke while saying so). It was counted once.
     */
    public function testAMessageThatAlreadyFailedAsksTheDatabaseNothing(): void
    {
        $session = $this->stored($this->session(7), 11);
        $message = $this->stored((new Message())->setStatus(Message::STATUS_FAILED), 501);
        $repository = $this->createMock(WidgetSessionRepository::class);
        $repository->expects($this->never())->method('refundFailedVisitorMessage');

        $this->assertFalse($this->createService(['sessionRepository' => $repository])->failVisitorMessage($session, $message));
    }

    /**
     * The reaper does not own the message. After its refund it reads the
     * message again and sets nothing on it: a status left to flush would be
     * written over whatever the message's own request stored in between.
     */
    public function testACallerThatDoesNotOwnTheMessageNamesTheStatusItFoundAndLeavesNothingToWrite(): void
    {
        $session = $this->stored($this->session(3), 11);
        $message = $this->stored((new Message())->setStatus('queued'), 501);
        $repository = $this->createMock(WidgetSessionRepository::class);
        $repository->expects($this->once())->method('refundFailedVisitorMessage')->with(11, 501, 'queued')->willReturn(true);
        $read = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('refresh')->willReturnCallback(static function (object $entity) use (&$read): void {
            $read[] = $entity;
        });

        $this->assertTrue($this->createService(['em' => $em, 'sessionRepository' => $repository])->failVisitorMessage($session, $message, 'queued'));
        $this->assertSame([$message, $session], $read);
        $this->assertSame('queued', $message->getStatus(), 'the status comes from the row, the reaper sets none');
    }

    public function testAnAnsweredVisitorMessageIsComplete(): void
    {
        $message = $this->stored((new Message())->setStatus('processing'), 501);
        $repository = $this->createMock(WidgetSessionRepository::class);
        $repository->expects($this->once())->method('completeVisitorMessage')->with(501)->willReturn(true);

        $this->assertTrue($this->createService(['sessionRepository' => $repository])->completeVisitorMessage($message));
        $this->assertSame('complete', $message->getStatus());
    }

    /**
     * The reaper gave the turn up while the answer was written and took the
     * message off the count. The answer does not bring it back: it stays
     * failed, and a failure after that finds nothing to refund.
     */
    public function testAnAnswerForAMessageThatFailedInTheMeantimeLeavesItFailed(): void
    {
        $session = $this->stored($this->session(7), 11);
        $message = $this->stored((new Message())->setStatus('processing'), 501);
        $repository = $this->createMock(WidgetSessionRepository::class);
        $repository->method('completeVisitorMessage')->willReturn(false);
        $repository->expects($this->never())->method('refundFailedVisitorMessage');
        $service = $this->createService(['sessionRepository' => $repository]);

        $this->assertFalse($service->completeVisitorMessage($message));
        $this->assertSame(Message::STATUS_FAILED, $message->getStatus());
        $this->assertFalse($service->failVisitorMessage($session, $message));
    }

    /**
     * The chat was deleted while the answer was written, and its messages
     * went first. Such a message is neither answered nor failed.
     */
    public function testAMessageThatIsGoneIsNeitherCompleteNorFailed(): void
    {
        $message = $this->stored((new Message())->setStatus('processing'), 501);
        $repository = $this->createStub(WidgetSessionRepository::class);
        $repository->method('completeVisitorMessage')->willReturn(null);

        $this->assertNull($this->createService(['sessionRepository' => $repository])->completeVisitorMessage($message));
        $this->assertSame('processing', $message->getStatus());
    }

    public function testAMessageThatWasNeverStoredIsCompleteWithoutAQuestionToTheDatabase(): void
    {
        $message = (new Message())->setStatus('processing');
        $repository = $this->createMock(WidgetSessionRepository::class);
        $repository->expects($this->never())->method('completeVisitorMessage');

        $this->assertTrue($this->createService(['sessionRepository' => $repository])->completeVisitorMessage($message));
        $this->assertSame('complete', $message->getStatus());
    }

    public function testAMessageThatWasNeverStoredWasNeverCounted(): void
    {
        $session = $this->session(3);
        $message = (new Message())->setStatus('processing');
        $repository = $this->createMock(WidgetSessionRepository::class);
        $repository->expects($this->never())->method('refundFailedVisitorMessage');

        $this->assertTrue($this->createService(['sessionRepository' => $repository])->failVisitorMessage($session, $message));
        $this->assertSame(Message::STATUS_FAILED, $message->getStatus());
        $this->assertSame(3, $session->getMessageCount());
    }

    public function testTheSessionsVisitorMessagesNameAreReadOnce(): void
    {
        $session = $this->session(1);
        $asked = [];
        $repository = $this->createStub(WidgetSessionRepository::class);
        $repository->method('findByIds')->willReturnCallback(static function (array $ids) use (&$asked, $session): array {
            $asked[] = $ids;

            return [11 => $session];
        });
        $visitor = static fn (?int $chatId, string $countedBy): Message => (new Message())->setMessageType('WDGT')->setDirection('IN')->setChatId($chatId)->setMeta('widget_session', $countedBy);

        $sessions = $this->createService(['sessionRepository' => $repository])->sessionsOfVisitorMessages([
            $visitor(41, '11'),
            $visitor(41, '11'),
            $visitor(52, '12'),
            $visitor(null, '13'),
            $visitor(63, '14')->setDirection('OUT'),
            $visitor(74, '15')->setMessageType('WEB'),
        ]);

        $this->assertSame([11 => $session], $sessions);
        $this->assertSame([[11, 12]], $asked, 'one read, each session once, only sessions that visitor messages name');
    }

    public function testAVisitorMessageNamesTheSessionThatCountsIt(): void
    {
        $session = $this->stored($this->session(2), 11);
        $message = (new Message())->setMessageType('WDGT')->setDirection('IN')->setChatId(41);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');

        $this->createService(['em' => $em])->countVisitorMessage($session, $message);

        $this->assertSame(3, $session->getMessageCount());
        $this->assertSame('11', $message->getMeta('widget_session'));
        $this->assertSame(11, WidgetSessionService::countedBy($message));
    }

    public function testASessionWithoutARowIsNotNamed(): void
    {
        $session = $this->session(0);
        $message = (new Message())->setMessageType('WDGT')->setDirection('IN')->setChatId(41);

        $this->createService()->countVisitorMessage($session, $message);

        $this->assertSame(1, $session->getMessageCount());
        $this->assertNull(WidgetSessionService::countedBy($message));
    }

    public function testOnlyAVisitorMessageWithAUsableNoteNamesASession(): void
    {
        $visitor = static fn (): Message => (new Message())->setMessageType('WDGT')->setDirection('IN')->setChatId(41);

        $this->assertNull(WidgetSessionService::countedBy($visitor()), 'a message from before the note');
        foreach (['', '0', '-3', '11a', ' 11', '1.5'] as $note) {
            $this->assertNull(WidgetSessionService::countedBy($visitor()->setMeta('widget_session', $note)), var_export($note, true));
        }
        $this->assertNull(WidgetSessionService::countedBy($visitor()->setMeta('widget_session', '11')->setDirection('OUT')), 'an answer');
        $this->assertNull(WidgetSessionService::countedBy($visitor()->setMeta('widget_session', '11')->setMessageType('WEB')), 'another channel');
        $this->assertSame(11, WidgetSessionService::countedBy($visitor()->setMeta('widget_session', '11')));
    }

    public function testAMessageWhoseSessionIsNotKnownFailsWithoutACount(): void
    {
        $message = $this->stored((new Message())->setStatus('processing'), 501);
        $repository = $this->createMock(WidgetSessionRepository::class);
        $repository->expects($this->once())->method('refundFailedVisitorMessage')->with(null, 501, 'processing')->willReturn(true);
        $read = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('refresh')->willReturnCallback(static function (object $entity) use (&$read): void {
            $read[] = $entity;
        });

        $this->assertTrue($this->createService(['em' => $em, 'sessionRepository' => $repository])->failVisitorMessage(null, $message, 'processing'));
        $this->assertSame([$message], $read, 'the message is read again, and there is no session to read');
        $this->assertSame('processing', $message->getStatus(), 'the statement wrote the status');
    }

    public function testMessagesTheWidgetDidNotCountAskForNoSession(): void
    {
        $repository = $this->createMock(WidgetSessionRepository::class);
        $repository->expects($this->never())->method('findByIds');
        $service = $this->createService(['sessionRepository' => $repository]);

        $this->assertSame([], $service->sessionsOfVisitorMessages([
            (new Message())->setMessageType('WDGT')->setDirection('OUT')->setChatId(41)->setMeta('widget_session', '11'),
            (new Message())->setMessageType('WEB')->setDirection('IN')->setChatId(41)->setMeta('widget_session', '11'),
            (new Message())->setMessageType('WDGT')->setDirection('IN')->setMeta('widget_session', '11'),
            (new Message())->setMessageType('WDGT')->setDirection('IN')->setChatId(41),
        ]));
        $this->assertFalse(WidgetSessionService::isVisitorMessage((new Message())->setMessageType('WDGT')->setDirection('OUT')->setChatId(41)), 'an answer or an operator message');
        $this->assertFalse(WidgetSessionService::isVisitorMessage((new Message())->setMessageType('WEB')->setDirection('IN')->setChatId(41)), 'a message of another channel');
        $this->assertFalse(WidgetSessionService::isVisitorMessage((new Message())->setMessageType('WDGT')->setDirection('IN')), 'a message without a chat');
        $this->assertTrue(WidgetSessionService::isVisitorMessage((new Message())->setMessageType('WDGT')->setDirection('IN')->setChatId(41)));
    }

    /**
     * @template T of WidgetSession|Message
     *
     * @param T $entity
     *
     * @return T
     */
    private function stored(WidgetSession|Message $entity, int $id): WidgetSession|Message
    {
        (new \ReflectionProperty($entity::class, 'id'))->setValue($entity, $id);

        return $entity;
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
