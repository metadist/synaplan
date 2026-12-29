<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\WidgetSession;
use App\Repository\WidgetSessionRepository;
use App\Service\Widget\WidgetSessionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A failed visitor message is taken off its session's cached count once,
 * whoever fails it and whatever they read before.
 *
 * Two processes get to the same session: the request that owns a message
 * and the reaper. Each holds the session as it read it. These tests play
 * the other process with the repository's statement while this one still
 * holds its earlier copy, and then read the row.
 */
final class WidgetSessionRefundTest extends KernelTestCase
{
    private const USER_ID = 987_654_341;

    private EntityManagerInterface $em;
    private WidgetSessionRepository $sessions;
    private WidgetSessionService $service;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->sessions = static::getContainer()->get(WidgetSessionRepository::class);
        $this->service = static::getContainer()->get(WidgetSessionService::class);
    }

    public function testTheMessageIsFailedAndTheCountGoesDownByOne(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);

        self::assertTrue($this->service->failVisitorMessage($session, $message));

        self::assertSame(Message::STATUS_FAILED, $this->storedStatus($message));
        self::assertSame(2, $this->storedCount($session));
        self::assertSame(2, $session->getMessageCount(), 'the session in memory is read again');
    }

    /**
     * Both workers read the session at 3. Each fails another message. The
     * count has to reach 1: neither writes "3 minus 1".
     */
    public function testTwoWorkersThatReadTheSameCountBothTakeTheirMessageOff(): void
    {
        [$session, $mine, $theirs] = $this->sessionWithMessages(3, ['processing', 'processing']);
        self::assertSame(3, $session->getMessageCount());

        // The other worker, in its own process.
        self::assertTrue($this->sessions->refundFailedVisitorMessage((int) $session->getId(), (int) $theirs->getId()));
        // This one still holds the session at 3.
        self::assertSame(3, $session->getMessageCount());
        self::assertTrue($this->service->failVisitorMessage($session, $mine));
        $this->em->flush();

        self::assertSame(1, $this->storedCount($session));
    }

    /**
     * The request that owns the message and the reaper fail it at the same
     * moment. It was counted once and is taken off once.
     */
    public function testTwoWorkersThatFailTheSameMessageTakeItOffOnce(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);

        self::assertTrue($this->sessions->refundFailedVisitorMessage((int) $session->getId(), (int) $message->getId()));
        // This worker still sees the message as processing.
        self::assertSame('processing', $message->getStatus());
        self::assertFalse($this->service->failVisitorMessage($session, $message));
        $this->em->flush();

        self::assertSame(2, $this->storedCount($session));
        self::assertSame(Message::STATUS_FAILED, $message->getStatus(), 'the message in memory is read again');
    }

    /**
     * The reaper found the message stuck, and its own request finished it
     * before the reaper wrote. A finished message is not failed and keeps
     * its count.
     */
    public function testAMessageFinishedSinceItWasReadIsNotFailed(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);
        $this->em->getConnection()->update('BMESSAGES', ['BSTATUS' => 'complete'], ['BID' => $message->getId()]);

        self::assertFalse($this->service->failVisitorMessage($session, $message, 'processing'));
        $this->em->flush();

        self::assertSame('complete', $this->storedStatus($message));
        self::assertSame('complete', $message->getStatus());
        self::assertSame(3, $this->storedCount($session));
    }

    /**
     * The reaper gave the turn up and took the message off the count, and
     * the answer arrived after that. The message stays failed, so it is not
     * answered and uncounted; a step that throws once the answer is stored
     * finds a failed message and refunds nothing more.
     */
    public function testAnAnswerAfterTheRefundLeavesTheMessageFailedAndIsNotRefundedTwice(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);
        // The reaper, in its own process.
        self::assertTrue($this->sessions->refundFailedVisitorMessage((int) $session->getId(), (int) $message->getId(), 'processing'));

        // The request that owns the message still holds it as processing and stores its answer.
        $message->setTopic('SHIPPING');
        self::assertFalse($this->service->completeVisitorMessage($message));
        $this->em->flush();

        self::assertSame(Message::STATUS_FAILED, $this->storedStatus($message));
        self::assertSame('SHIPPING', $this->em->getConnection()->fetchOne('SELECT BTOPIC FROM BMESSAGES WHERE BID = ?', [$message->getId()]), 'what the turn changed on the row is still written');
        self::assertSame(2, $this->storedCount($session));

        // A step after the answer throws, and the stream fails the message.
        self::assertFalse($this->service->failVisitorMessage($session, $message));
        $this->em->flush();

        self::assertSame(Message::STATUS_FAILED, $this->storedStatus($message));
        self::assertSame(2, $this->storedCount($session));
    }

    /**
     * The usual order: the answer is stored, then a later step throws. The
     * message was complete, is failed now, and is taken off once.
     */
    public function testAnAnsweredMessageIsCompleteAndAFailureAfterThatRefundsItOnce(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);

        self::assertTrue($this->service->completeVisitorMessage($message));
        self::assertSame('complete', $this->storedStatus($message), 'written by the statement, before any flush');
        // Asked again, a message that is complete already is still complete.
        self::assertTrue($this->service->completeVisitorMessage($message));
        $this->em->flush();
        self::assertSame(3, $this->storedCount($session));

        self::assertTrue($this->service->failVisitorMessage($session, $message));
        $this->em->flush();

        self::assertSame(Message::STATUS_FAILED, $this->storedStatus($message));
        self::assertSame(2, $this->storedCount($session));
    }

    /**
     * The reaper flushes once for its whole batch. After its refund it holds
     * nothing to write for the message, so a status the message's own
     * request stores between the refund and that flush is not written over.
     */
    public function testTheReapersFlushWritesNoStatusOverALaterOne(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);

        self::assertTrue($this->service->failVisitorMessage($session, $message, 'processing'));
        self::assertSame(Message::STATUS_FAILED, $message->getStatus(), 'read from the row');
        // The request that owns the message, in its own process, before the reaper flushes.
        $this->em->getConnection()->update('BMESSAGES', ['BSTATUS' => 'complete'], ['BID' => $message->getId()]);
        $this->em->flush();

        self::assertSame('complete', $this->storedStatus($message));
    }

    /**
     * The same between the reaper's refund and its flush, with the request's
     * real completion: the message stays failed and off the count.
     */
    public function testAnAnswerBetweenTheReapersRefundAndItsFlushChangesNothing(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);

        self::assertTrue($this->service->failVisitorMessage($session, $message, 'processing'));
        self::assertFalse($this->sessions->completeVisitorMessage((int) $message->getId()));
        $this->em->flush();

        self::assertSame(Message::STATUS_FAILED, $this->storedStatus($message));
        self::assertSame(2, $this->storedCount($session));
    }

    /**
     * The session was deleted after the reaper read its batch. There is no
     * count to take from, and the message is failed all the same: it must
     * not stay stuck, and the rest of the batch goes on.
     */
    public function testAMessageWhoseSessionWasDeletedMeanwhileIsStillFailed(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);
        $this->em->getConnection()->delete('BWIDGET_SESSIONS', ['BID' => $session->getId()]);

        self::assertTrue($this->service->failVisitorMessage($session, $message, 'processing'));
        $this->em->flush();

        self::assertSame(Message::STATUS_FAILED, $this->storedStatus($message));
        self::assertSame(Message::STATUS_FAILED, $message->getStatus());
        self::assertFalse($this->em->getConnection()->fetchOne('SELECT BID FROM BWIDGET_SESSIONS WHERE BID = ?', [$session->getId()]), 'the flush did not bring the session back');
    }

    /**
     * The answer store completes the message and stores the answer in one
     * transaction. Rolled back, the message waits as before, so the reaper
     * still finds it and takes it off the count.
     */
    public function testACompletionThatIsRolledBackLeavesTheMessageForTheReaper(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);
        $connection = $this->em->getConnection();

        $connection->beginTransaction();
        self::assertTrue($this->service->completeVisitorMessage($message));
        $connection->rollBack();

        self::assertSame('processing', $this->storedStatus($message));
        self::assertTrue($this->sessions->refundFailedVisitorMessage((int) $session->getId(), (int) $message->getId(), 'processing'));
        self::assertSame(2, $this->storedCount($session));
    }

    /**
     * A count another request added after this worker read the session
     * stays: the refund takes one off what the row holds now.
     */
    public function testACountAddedSinceTheSessionWasReadSurvivesTheRefund(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);
        $this->em->getConnection()->update('BWIDGET_SESSIONS', ['BMESSAGECOUNT' => 4], ['BID' => $session->getId()]);

        self::assertTrue($this->service->failVisitorMessage($session, $message));
        $this->em->flush();

        self::assertSame(3, $this->storedCount($session));
    }

    public function testTheCountNeverDropsBelowZero(): void
    {
        [$session, $message] = $this->sessionWithMessages(0, ['processing']);

        self::assertTrue($this->service->failVisitorMessage($session, $message));

        self::assertSame(Message::STATUS_FAILED, $this->storedStatus($message));
        self::assertSame(0, $this->storedCount($session));
    }

    /**
     * Earlier releases took the chat id from the browser, so the session a
     * chat names today need not be the one that counted a message in it: a
     * test session was unlinked from the chat and a visitor's session uses
     * it now. The message names its session, and only that one is refunded.
     */
    public function testTheRefundGoesToTheSessionTheMessageNamesNotToTheOneOfItsChat(): void
    {
        [$visitors, $unrelated] = $this->sessionWithMessages(7, ['complete']);
        $counting = (new WidgetSession())->setWidgetId('wdg_refund')->setSessionId('test_'.bin2hex(random_bytes(6)));
        $counting->setMessageCount(3);
        $this->em->persist($counting);
        $this->em->flush();
        $message = $this->visitorMessage($unrelated->getChat(), 'processing');
        $this->service->countVisitorMessage($counting, $message);
        $this->em->flush();

        $found = $this->service->sessionsOfVisitorMessages([$message, $unrelated]);
        self::assertSame([(int) $counting->getId()], array_keys($found), 'the session the message names, not the one of its chat');
        self::assertTrue($this->service->failVisitorMessage($found[(int) $counting->getId()], $message, 'processing'));

        self::assertSame(Message::STATUS_FAILED, $this->storedStatus($message));
        self::assertSame([3, 7], [$this->storedCount($counting), $this->storedCount($visitors)], 'the count it added is taken back; the session of the chat keeps its own');
    }

    /**
     * A message from before the widget noted its session names none. It is
     * failed while it is still stuck, and the session of its chat keeps its
     * count: nobody knows that this session counted it.
     */
    public function testAMessageThatNamesNoSessionIsFailedAndMovesNoCount(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);

        self::assertSame([], $this->service->sessionsOfVisitorMessages([$message]));
        self::assertTrue($this->service->failVisitorMessage(null, $message, 'processing'));
        $this->em->flush();

        self::assertSame(Message::STATUS_FAILED, $this->storedStatus($message));
        self::assertSame(Message::STATUS_FAILED, $message->getStatus());
        self::assertSame(3, $this->storedCount($session));
    }

    /**
     * A message whose row is gone was deleted with its chat. It is not
     * reported as answered: the caller would store an answer to nothing.
     */
    public function testAMessageThatWasDeletedIsNotReportedAsAnswered(): void
    {
        [, $message] = $this->sessionWithMessages(3, ['processing']);
        $id = (int) $message->getId();
        $this->em->getConnection()->executeStatement('DELETE FROM BMESSAGES WHERE BID = '.$id);

        self::assertNull($this->sessions->completeVisitorMessage($id));
    }

    /**
     * No session is known, and the request that owns the message answered
     * it after the reaper read it. The answered message stays answered, and
     * the reaper's later flush has no status of its own to write.
     */
    public function testAMessageThatNamesNoSessionAndWasAnsweredMeanwhileStaysAnswered(): void
    {
        [$session, $message] = $this->sessionWithMessages(3, ['processing']);
        self::assertTrue($this->sessions->completeVisitorMessage((int) $message->getId()));

        self::assertFalse($this->service->failVisitorMessage(null, $message, 'processing'));
        $this->em->flush();

        self::assertSame('complete', $this->storedStatus($message));
        self::assertSame('complete', $message->getStatus());
        self::assertSame(3, $this->storedCount($session));
    }

    /** A session that was deleted is not found, and its message names nobody to refund. */
    public function testASessionThatIsGoneIsNotFound(): void
    {
        [$session, $unrelated] = $this->sessionWithMessages(3, ['complete']);
        $message = $this->visitorMessage($unrelated->getChat(), 'processing');
        $this->service->countVisitorMessage($session, $message);
        $this->em->flush();
        self::assertSame((int) $session->getId(), WidgetSessionService::countedBy($message));
        $this->em->getConnection()->delete('BWIDGET_SESSIONS', ['BID' => $session->getId()]);
        $this->em->clear();

        $stale = $this->em->find(Message::class, $message->getId());
        self::assertInstanceOf(Message::class, $stale);
        self::assertSame((int) $session->getId(), WidgetSessionService::countedBy($stale), 'the note is stored with the message');
        self::assertSame([], $this->service->sessionsOfVisitorMessages([$stale]));
    }

    /**
     * @param list<string> $statuses one visitor message per status
     *
     * @return array{0: WidgetSession, 1: Message, 2?: Message}
     */
    private function sessionWithMessages(int $count, array $statuses): array
    {
        $chat = (new Chat())->setUserId(self::USER_ID)->setTitle('Widget refund')->setSource('widget');
        $this->em->persist($chat);
        $this->em->flush();

        $session = (new WidgetSession())->setWidgetId('wdg_refund')->setSessionId('sess_'.bin2hex(random_bytes(6)));
        $session->setChatId($chat->getId());
        $session->setMessageCount($count);
        $this->em->persist($session);

        $messages = [];
        foreach ($statuses as $status) {
            $messages[] = $this->visitorMessage($chat, $status);
        }
        $this->em->flush();

        return [$session, ...$messages];
    }

    /** A visitor message of this chat, persisted and not flushed. It names no session. */
    private function visitorMessage(?Chat $chat, string $status): Message
    {
        self::assertInstanceOf(Chat::class, $chat);
        $message = (new Message())
            ->setUserId(self::USER_ID)
            ->setChat($chat)
            ->setChatId($chat->getId())
            ->setText('Do you ship to Austria?')
            ->setDirection('IN')
            ->setStatus($status)
            ->setMessageType('WDGT')
            ->setTrackingId(time())
            ->setProviderIndex('widget')
            ->setDateTime(date('YmdHis'))
            ->setUnixTimestamp(time());
        $this->em->persist($message);

        return $message;
    }

    private function storedStatus(Message $message): string
    {
        return (string) $this->em->getConnection()->fetchOne('SELECT BSTATUS FROM BMESSAGES WHERE BID = ?', [$message->getId()]);
    }

    private function storedCount(WidgetSession $session): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT BMESSAGECOUNT FROM BWIDGET_SESSIONS WHERE BID = ?', [$session->getId()]);
    }
}
