<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\WidgetSession;
use App\Repository\MessageRepository;
use App\Repository\StaleFileQuery;
use App\Repository\WidgetSessionRepository;
use App\Service\Chat\ChatTitleService;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Chat\StuckChatReaper;
use App\Service\File\FileFailure;
use App\Service\File\Index\FileIndexer;
use App\Service\Widget\WidgetSessionService;
use App\Tests\Support\ChatOfOnePerson;
use App\Tests\Support\ChatRunServiceFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\Translation\TranslatorInterface;

final class StuckChatReaperTest extends TestCase
{
    public function testReapMarksStaleRowsAndSkipsFreshCopy(): void
    {
        $staleMessage = new Message();
        $staleMessage->setStatus('processing');
        $staleMessage->setText('');
        $staleMessage->setLanguage('en');
        $staleMessage->setUnixTimestamp(1_699_000_000);

        $partial = new Message();
        $partial->setStatus('queued');
        $partial->setText('partial answer so far');
        $partial->setUnixTimestamp(1_699_000_000);

        $extracting = new File();
        $extracting->setStatus('extracting');
        $extracting->setUpdatedAt(1_699_000_000);

        $vectorizing = new File();
        $vectorizing->setStatus('vectorizing');
        $vectorizing->setVectorState(File::VECTOR_STATE_PENDING);
        $vectorizing->setUpdatedAt(1_699_000_000);

        // Its run is only waiting for a worker: the indexer wakes it.
        $waiting = new File();
        $waiting->setStatus('vectorizing');
        $waiting->setUpdatedAt(1_699_000_000);

        $messages = $this->createMock(MessageRepository::class);
        $messages->expects(self::once())
            ->method('findStaleNonTerminal')
            ->with(self::anything(), StuckChatReaper::MESSAGE_STATUSES)
            ->willReturn([$staleMessage, $partial]);

        $files = $this->createMock(StaleFileQuery::class);
        $files->expects(self::exactly(2))
            ->method('find')
            ->willReturnCallback(static fn (int $cutoff, array $statuses): array => match ($statuses) {
                ['extracting'] => 1_700_000_000 - StuckChatReaper::FILE_TTL_SECONDS === $cutoff ? [$extracting] : [],
                ['vectorizing'] => 1_700_000_000 - StuckChatReaper::INDEX_TTL_SECONDS === $cutoff ? [$vectorizing, $waiting] : [],
                default => [],
            });
        $indexer = $this->createMock(FileIndexer::class);
        $indexer->expects(self::exactly(2))->method('revive')->willReturnCallback(static fn (File $file): bool => $file === $waiting);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('contains')->willReturn(false);
        $em->expects(self::exactly(2))->method('flush');

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('The selected model took too long to answer. Please try again or switch to a different model.');

        $reaper = new StuckChatReaper($messages, $files, $em, $translator, $this->runs(), ChatRunServiceFactory::withoutRedis($messages), ChatOfOnePerson::shared(), $this->widgetSessions(), $indexer);
        $result = $reaper->reap(1_700_000_000);

        self::assertSame(2, $result['messages']);
        self::assertSame(2, $result['files']);
        self::assertSame(Message::STATUS_FAILED, $staleMessage->getStatus());
        self::assertNotSame('', trim($staleMessage->getText()));
        self::assertSame(Message::STATUS_FAILED, $partial->getStatus());
        self::assertSame('partial answer so far', $partial->getText());
        self::assertSame('error', $extracting->getStatus());
        self::assertSame(File::VECTOR_STATE_FAILED, $extracting->getVectorState());
        self::assertSame(FileFailure::INTERRUPTED, $extracting->getFailure());
        self::assertSame('vectorizing', $waiting->getStatus());
    }

    public function testReapDoesNotOverwriteARowThatFinishedAfterTheScan(): void
    {
        $completed = new Message();
        $completed->setStatus('processing');
        $completed->setText('');

        $vectorized = new File();
        $vectorized->setStatus('extracting');

        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findStaleNonTerminal')->willReturn([$completed]);
        $files = $this->createStub(StaleFileQuery::class);
        $files->method('find')->willReturn([$vectorized]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('contains')->willReturn(true);
        $em->method('refresh')->willReturnCallback(static function (object $entity): void {
            if ($entity instanceof Message) {
                $entity->setStatus('complete');
            }
            if ($entity instanceof File) {
                $entity->setStatus('processed');
            }
        });
        $em->expects(self::never())->method('flush');

        $reaper = new StuckChatReaper(
            $messages,
            $files,
            $em,
            $this->createStub(TranslatorInterface::class),
            $this->runs(),
            ChatRunServiceFactory::withoutRedis($messages),
            ChatOfOnePerson::shared(),
            $this->widgetSessions(),
            $this->indexer(),
        );

        self::assertSame(['messages' => 0, 'files' => 0], $reaper->reap(1_700_000_000));
        self::assertSame('complete', $completed->getStatus());
        self::assertSame('processed', $vectorized->getStatus());
    }

    public function testReapDoesNotPutTimeoutCopyOnAnInboundRow(): void
    {
        $inbound = new Message();
        $inbound->setStatus('processing');
        $inbound->setDirection('IN');
        $inbound->setText('');
        $inbound->setUnixTimestamp(1_699_000_000);

        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findStaleNonTerminal')->willReturn([$inbound]);
        $files = $this->createStub(StaleFileQuery::class);
        $files->method('find')->willReturn([]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('contains')->willReturn(false);
        $em->expects(self::once())->method('flush');

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::never())->method('trans');

        $reaper = new StuckChatReaper($messages, $files, $em, $translator, $this->runs(), ChatRunServiceFactory::withoutRedis($messages), ChatOfOnePerson::shared(), $this->widgetSessions(), $this->indexer());
        $result = $reaper->reap(1_700_000_000);

        self::assertSame(1, $result['messages']);
        self::assertSame(Message::STATUS_FAILED, $inbound->getStatus());
        self::assertSame('', $inbound->getText());
    }

    public function testReapIsNoopWhenNothingIsStale(): void
    {
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findStaleNonTerminal')->willReturn([]);
        $files = $this->createStub(StaleFileQuery::class);
        $files->method('find')->willReturn([]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        $reaper = new StuckChatReaper(
            $messages,
            $files,
            $em,
            $this->createStub(TranslatorInterface::class),
            $this->runs(),
            ChatRunServiceFactory::withoutRedis($messages),
            ChatOfOnePerson::shared(),
            $this->widgetSessions(),
            $this->indexer(),
        );

        self::assertSame(['messages' => 0, 'files' => 0], $reaper->reap());
    }

    public function testTheAnswerOfARunThatStillWaitsOrWorksIsLeftAlone(): void
    {
        $waiting = $this->runRow('run-waiting');
        $gone = $this->runRow('run-gone');
        $ended = $this->runRow('run-ended');

        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findStaleNonTerminal')->willReturn([$waiting, $gone, $ended]);
        $files = $this->createStub(StaleFileQuery::class);
        $files->method('find')->willReturn([]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('contains')->willReturn(false);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('The selected model took too long to answer.');

        $live = $this->createStub(ChatRunState::class);
        $live->method('isTerminal')->willReturn(false);
        $over = $this->createStub(ChatRunState::class);
        $over->method('isTerminal')->willReturn(true);
        $runs = $this->createStub(ChatRunStore::class);
        $runs->method('load')->willReturnMap([['run-waiting', $live], ['run-gone', null], ['run-ended', $over]]);

        $result = (new StuckChatReaper($messages, $files, $em, $translator, $runs, ChatRunServiceFactory::withoutRedis($messages), ChatOfOnePerson::shared(), $this->widgetSessions(), $this->indexer()))->reap(1_700_000_000);

        self::assertSame(2, $result['messages']);
        self::assertSame('processing', $waiting->getStatus(), 'A run that waits for its person has no deadline.');
        self::assertSame('', $waiting->getText());
        self::assertSame(Message::STATUS_FAILED, $gone->getStatus(), 'A row whose run is gone is stuck like any other.');
        self::assertSame(Message::STATUS_FAILED, $ended->getStatus());
    }

    /**
     * The widget counted the visitor's message when it stored it. The quota
     * and the export skip a failed message, so the session's counter goes
     * down with it.
     */
    public function testAStuckVisitorMessageOfTheWidgetNoLongerCountsForItsSession(): void
    {
        $visitor = $this->stored($this->visitorMessage(41, 11), 501);
        $session = $this->stored((new WidgetSession())->setMessageCount(3), 11);
        $asked = [];
        $refunds = [];
        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('findByIds')->willReturnCallback(static function (array $ids) use (&$asked, $session): array {
            $asked[] = $ids;

            return [11 => $session];
        });
        $sessions->method('refundFailedVisitorMessage')->willReturnCallback(static function (?int $sessionId, int $messageId, ?string $onlyFromStatus) use (&$refunds): bool {
            $refunds[] = [$sessionId, $messageId, $onlyFromStatus];

            return true;
        });

        // The answer of the same chat hangs too, and a second visitor message of it.
        $answer = $this->stored($this->visitorMessage(41, 11)->setDirection('OUT'), 502);
        $second = $this->stored($this->visitorMessage(41, 11), 503);

        $read = [];
        $rows = $this->createStub(EntityManagerInterface::class);
        $rows->method('refresh')->willReturnCallback(static function (object $entity) use (&$read): void {
            $read[] = $entity;
        });

        $result = $this->reaperFor([$visitor, $answer, $second], $sessions, null, $rows)->reap(1_700_000_000);

        self::assertSame(3, $result['messages']);
        self::assertSame([$visitor, $session, $second, $session], $read, 'a refunded message is read again');
        self::assertSame('processing', $visitor->getStatus(), 'the reaper sets no status of its own: its flush would write it over a later one');
        self::assertSame(Message::STATUS_FAILED, $answer->getStatus());
        self::assertSame([[11]], $asked, 'the sessions of the whole batch are read once');
        self::assertSame([[11, 501, 'processing'], [11, 503, 'processing']], $refunds, 'only while the row is still stuck the way the reaper found it, and never for an answer');
    }

    /**
     * A visitor message from before the widget noted the counting session
     * names none. Its chat does not say who counted it: earlier releases
     * took the chat id from the browser. It is failed, only while it is
     * still stuck, and no session is asked for and no counter is touched.
     */
    public function testAVisitorMessageThatNamesNoSessionIsFailedWhileStuckAndMovesNoCounter(): void
    {
        $visitor = $this->stored($this->visitorMessage(41), 501);
        $refunds = [];
        $sessions = $this->createMock(WidgetSessionRepository::class);
        $sessions->expects(self::never())->method('findByIds');
        $sessions->method('refundFailedVisitorMessage')->willReturnCallback(static function (?int $sessionId, int $messageId, ?string $onlyFromStatus) use (&$refunds): bool {
            $refunds[] = [$sessionId, $messageId, $onlyFromStatus];

            return true;
        });

        $result = $this->reaperFor([$visitor], $sessions)->reap(1_700_000_000);

        self::assertSame(1, $result['messages']);
        self::assertSame([[null, 501, 'processing']], $refunds, 'no session, and only from the status the reaper found');
        self::assertSame('processing', $visitor->getStatus(), 'the statement wrote the status; the reaper schedules none');
    }

    /**
     * Its request answered it between the reaper's read and its write. No
     * session is known, and the answered message is still left alone.
     */
    public function testAVisitorMessageThatNamesNoSessionAndWasAnsweredMeanwhileIsLeftAlone(): void
    {
        $visitor = $this->stored($this->visitorMessage(41), 501);
        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('refundFailedVisitorMessage')->willReturn(false);

        $result = $this->reaperFor([$visitor], $sessions)->reap(1_700_000_000);

        self::assertSame(0, $result['messages']);
        self::assertSame('processing', $visitor->getStatus(), 'no failed status is left for the flush to write over the answer');
    }

    /**
     * The request that owns the message finished or failed it between the
     * reaper's read and its write. The message is theirs: it is not failed
     * here, not counted as reaped, and its count is not taken back twice.
     */
    public function testAVisitorMessageItsOwnRequestMovedOnIsLeftAlone(): void
    {
        $visitor = $this->stored($this->visitorMessage(41, 11), 501);
        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('findByIds')->willReturn([11 => $this->stored((new WidgetSession())->setMessageCount(3), 11)]);
        $sessions->method('refundFailedVisitorMessage')->willReturn(false);

        $result = $this->reaperFor([$visitor], $sessions)->reap(1_700_000_000);

        self::assertSame(0, $result['messages']);
        self::assertSame('processing', $visitor->getStatus());
    }

    /**
     * Only a visitor message was counted when it was stored: an answer row
     * of the widget and a message of another channel move no counter.
     */
    public function testAStuckRowThatNoSessionCountedMovesNoCounter(): void
    {
        $answer = $this->visitorMessage(41, 11)->setDirection('OUT');
        $appMessage = $this->visitorMessage(41, 11)->setMessageType('WEB');
        $withoutChat = $this->visitorMessage(null, 11);
        $sessions = $this->createMock(WidgetSessionRepository::class);
        $sessions->expects(self::never())->method('findByIds');
        $sessions->expects(self::never())->method('refundFailedVisitorMessage');

        $result = $this->reaperFor([$answer, $appMessage, $withoutChat], $sessions)->reap(1_700_000_000);

        self::assertSame(3, $result['messages']);
        self::assertSame(Message::STATUS_FAILED, $answer->getStatus());
        self::assertSame(Message::STATUS_FAILED, $appMessage->getStatus());
        self::assertSame(Message::STATUS_FAILED, $withoutChat->getStatus());
    }

    /**
     * Where several people write, a stuck question gets no answer and says
     * so. No widget session counted it, so no counter moves.
     */
    public function testAStuckQuestionInASharedChatIsUnansweredAndMovesNoCounter(): void
    {
        $question = $this->stored($this->visitorMessage(41, 11), 501);
        $sessions = $this->createMock(WidgetSessionRepository::class);
        $sessions->method('findByIds')->willReturn([11 => $this->stored((new WidgetSession())->setMessageCount(3), 11)]);
        $sessions->expects(self::never())->method('refundFailedVisitorMessage');

        $result = $this->reaperFor([$question], $sessions, ChatOfOnePerson::joinedByOthers())->reap(1_700_000_000);

        self::assertSame(1, $result['messages']);
        self::assertSame(Message::STATUS_UNANSWERED, $question->getStatus());
    }

    public function testAVisitorMessageWhoseSessionIsGoneIsStillFailed(): void
    {
        $visitor = $this->stored($this->visitorMessage(41, 11), 501);
        $refunds = [];
        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('findByIds')->willReturn([]);
        $sessions->method('refundFailedVisitorMessage')->willReturnCallback(static function (?int $sessionId, int $messageId, ?string $onlyFromStatus) use (&$refunds): bool {
            $refunds[] = [$sessionId, $messageId, $onlyFromStatus];

            return true;
        });

        $result = $this->reaperFor([$visitor], $sessions)->reap(1_700_000_000);

        self::assertSame(1, $result['messages']);
        self::assertSame([[null, 501, 'processing']], $refunds);
    }

    /** A row that was never stored has nothing in the database to decide on. */
    public function testAVisitorMessageWithoutARowIsFailedInMemory(): void
    {
        $visitor = $this->visitorMessage(41);
        $sessions = $this->createMock(WidgetSessionRepository::class);
        $sessions->expects(self::never())->method('refundFailedVisitorMessage');

        $this->reaperFor([$visitor], $sessions)->reap(1_700_000_000);

        self::assertSame(Message::STATUS_FAILED, $visitor->getStatus());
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

    /**
     * @param int|null $countedBy the session the message names as the one that counted it
     */
    private function visitorMessage(?int $chatId, ?int $countedBy = null): Message
    {
        $message = (new Message())
            ->setStatus('processing')
            ->setDirection('IN')
            ->setMessageType('WDGT')
            ->setText('Do you ship to Austria?')
            ->setUnixTimestamp(1_699_000_000)
            ->setChatId($chatId);

        return null === $countedBy ? $message : $message->setMeta('widget_session', (string) $countedBy);
    }

    /**
     * @param list<Message> $stale
     */
    private function reaperFor(array $stale, WidgetSessionRepository $sessions, ?SharedChats $shared = null, ?EntityManagerInterface $rows = null): StuckChatReaper
    {
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findStaleNonTerminal')->willReturn($stale);
        $files = $this->createStub(StaleFileQuery::class);
        $files->method('find')->willReturn([]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('contains')->willReturn(false);

        return new StuckChatReaper($messages, $files, $em, $this->createStub(TranslatorInterface::class), $this->runs(), ChatRunServiceFactory::withoutRedis($messages), $shared ?? ChatOfOnePerson::shared(), $this->widgetSessions($sessions, $rows), $this->indexer());
    }

    private function runRow(string $runId): Message
    {
        $row = new Message();
        $row->setStatus('processing');
        $row->setDirection('OUT');
        $row->setText('');
        $row->setLanguage('en');
        $row->setUnixTimestamp(1_699_000_000);
        $row->setMeta(ChatRunDelivery::META, $runId);

        return $row;
    }

    private function runs(): ChatRunStore
    {
        return $this->createStub(ChatRunStore::class);
    }

    /**
     * @param EntityManagerInterface|null $rows the entity manager the session service reads rows again with
     */
    private function widgetSessions(?WidgetSessionRepository $sessions = null, ?EntityManagerInterface $rows = null): WidgetSessionService
    {
        return new WidgetSessionService(
            $rows ?? $this->createStub(EntityManagerInterface::class),
            $sessions ?? $this->createStub(WidgetSessionRepository::class),
            $this->createStub(MessageRepository::class),
            $this->createStub(ChatTitleService::class),
            new NullLogger(),
        );
    }

    private function indexer(): FileIndexer
    {
        return $this->createStub(FileIndexer::class);
    }
}
