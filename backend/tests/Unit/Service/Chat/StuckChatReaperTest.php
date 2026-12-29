<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\WidgetSession;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Chat\ChatTitleService;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Chat\StuckChatReaper;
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

        $messages = $this->createMock(MessageRepository::class);
        $messages->expects(self::once())
            ->method('findStaleNonTerminal')
            ->with(self::anything(), StuckChatReaper::MESSAGE_STATUSES)
            ->willReturn([$staleMessage, $partial]);

        $files = $this->createMock(FileRepository::class);
        $files->expects(self::once())
            ->method('findStaleProcessing')
            ->with(self::anything(), StuckChatReaper::FILE_STATUSES)
            ->willReturn([$extracting, $vectorizing]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('contains')->willReturn(false);
        $em->expects(self::once())->method('flush');

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('The selected model took too long to answer. Please try again or switch to a different model.');

        $reaper = new StuckChatReaper($messages, $files, $em, $translator, $this->runs(), ChatRunServiceFactory::withoutRedis($messages), ChatOfOnePerson::shared(), $this->widgetSessions());
        $result = $reaper->reap(1_700_000_000);

        self::assertSame(2, $result['messages']);
        self::assertSame(2, $result['files']);
        self::assertSame(Message::STATUS_FAILED, $staleMessage->getStatus());
        self::assertNotSame('', trim($staleMessage->getText()));
        self::assertSame(Message::STATUS_FAILED, $partial->getStatus());
        self::assertSame('partial answer so far', $partial->getText());
        self::assertSame('error', $extracting->getStatus());
        self::assertSame('error', $vectorizing->getStatus());
        self::assertSame(File::VECTOR_STATE_FAILED, $vectorizing->getVectorState());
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
        $files = $this->createStub(FileRepository::class);
        $files->method('findStaleProcessing')->willReturn([$vectorized]);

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
        $files = $this->createStub(FileRepository::class);
        $files->method('findStaleProcessing')->willReturn([]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('contains')->willReturn(false);
        $em->expects(self::once())->method('flush');

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::never())->method('trans');

        $reaper = new StuckChatReaper($messages, $files, $em, $translator, $this->runs(), ChatRunServiceFactory::withoutRedis($messages), ChatOfOnePerson::shared(), $this->widgetSessions());
        $result = $reaper->reap(1_700_000_000);

        self::assertSame(1, $result['messages']);
        self::assertSame(Message::STATUS_FAILED, $inbound->getStatus());
        self::assertSame('', $inbound->getText());
    }

    public function testReapIsNoopWhenNothingIsStale(): void
    {
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findStaleNonTerminal')->willReturn([]);
        $files = $this->createStub(FileRepository::class);
        $files->method('findStaleProcessing')->willReturn([]);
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
        $files = $this->createStub(FileRepository::class);
        $files->method('findStaleProcessing')->willReturn([]);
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

        $result = (new StuckChatReaper($messages, $files, $em, $translator, $runs, ChatRunServiceFactory::withoutRedis($messages), ChatOfOnePerson::shared(), $this->widgetSessions()))->reap(1_700_000_000);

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
        $visitor = $this->stored($this->visitorMessage(41), 501);
        $session = $this->stored((new WidgetSession())->setMessageCount(3), 11);
        $asked = [];
        $refunds = [];
        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('findOneBy')->willReturnCallback(static function (array $criteria) use (&$asked, $session): WidgetSession {
            $asked[] = $criteria;

            return $session;
        });
        $sessions->method('refundFailedVisitorMessage')->willReturnCallback(static function (int $sessionId, int $messageId, ?string $onlyFromStatus) use (&$refunds): bool {
            $refunds[] = [$sessionId, $messageId, $onlyFromStatus];

            return true;
        });

        $result = $this->reaperFor([$visitor], $sessions)->reap(1_700_000_000);

        self::assertSame(1, $result['messages']);
        self::assertSame(Message::STATUS_FAILED, $visitor->getStatus());
        self::assertSame([['chatId' => 41]], $asked);
        self::assertSame([[11, 501, 'processing']], $refunds, 'only while the row is still stuck the way the reaper found it');
    }

    /**
     * The request that owns the message finished or failed it between the
     * reaper's read and its write. The message is theirs: it is not failed
     * here, not counted as reaped, and its count is not taken back twice.
     */
    public function testAVisitorMessageItsOwnRequestMovedOnIsLeftAlone(): void
    {
        $visitor = $this->stored($this->visitorMessage(41), 501);
        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('findOneBy')->willReturn($this->stored((new WidgetSession())->setMessageCount(3), 11));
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
        $answer = $this->visitorMessage(41)->setDirection('OUT');
        $appMessage = $this->visitorMessage(41)->setMessageType('WEB');
        $withoutChat = $this->visitorMessage(null);
        $sessions = $this->createMock(WidgetSessionRepository::class);
        $sessions->expects(self::never())->method('findOneBy');

        $result = $this->reaperFor([$answer, $appMessage, $withoutChat], $sessions)->reap(1_700_000_000);

        self::assertSame(3, $result['messages']);
        self::assertSame(Message::STATUS_FAILED, $answer->getStatus());
        self::assertSame(Message::STATUS_FAILED, $appMessage->getStatus());
        self::assertSame(Message::STATUS_FAILED, $withoutChat->getStatus());
    }

    /**
     * Where several people write, a stuck question gets no answer and says
     * so. No widget session counted it, so none is asked.
     */
    public function testAStuckQuestionInASharedChatIsUnansweredAndMovesNoCounter(): void
    {
        $question = $this->stored($this->visitorMessage(41), 501);
        $sessions = $this->createMock(WidgetSessionRepository::class);
        $sessions->expects(self::never())->method('findOneBy');
        $sessions->expects(self::never())->method('refundFailedVisitorMessage');

        $result = $this->reaperFor([$question], $sessions, ChatOfOnePerson::joinedByOthers())->reap(1_700_000_000);

        self::assertSame(1, $result['messages']);
        self::assertSame(Message::STATUS_UNANSWERED, $question->getStatus());
    }

    public function testAVisitorMessageWhoseSessionIsGoneIsStillFailed(): void
    {
        $visitor = $this->visitorMessage(41);
        $sessions = $this->createStub(WidgetSessionRepository::class);
        $sessions->method('findOneBy')->willReturn(null);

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

    private function visitorMessage(?int $chatId): Message
    {
        return (new Message())
            ->setStatus('processing')
            ->setDirection('IN')
            ->setMessageType('WDGT')
            ->setText('Do you ship to Austria?')
            ->setUnixTimestamp(1_699_000_000)
            ->setChatId($chatId);
    }

    /**
     * @param list<Message> $stale
     */
    private function reaperFor(array $stale, WidgetSessionRepository $sessions, ?SharedChats $shared = null): StuckChatReaper
    {
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findStaleNonTerminal')->willReturn($stale);
        $files = $this->createStub(FileRepository::class);
        $files->method('findStaleProcessing')->willReturn([]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('contains')->willReturn(false);

        return new StuckChatReaper($messages, $files, $em, $this->createStub(TranslatorInterface::class), $this->runs(), ChatRunServiceFactory::withoutRedis($messages), $shared ?? ChatOfOnePerson::shared(), $this->widgetSessions($sessions));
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

    private function widgetSessions(?WidgetSessionRepository $sessions = null): WidgetSessionService
    {
        return new WidgetSessionService(
            $this->createStub(EntityManagerInterface::class),
            $sessions ?? $this->createStub(WidgetSessionRepository::class),
            $this->createStub(MessageRepository::class),
            $this->createStub(ChatTitleService::class),
            new NullLogger(),
        );
    }
}
