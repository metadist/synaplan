<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Controller\StreamController;
use App\Entity\Chat;
use App\Entity\User;
use App\Message\ExtractMemoriesCommand;
use App\Service\Chat\ChatTitleService;
use App\Service\Chat\ConversationSummaryRefreshDispatcher;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnFinisher;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Memory\MemoryExtractionDispatcher;
use App\Service\Message\MessageForwardingService;
use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Project\Brief\ProjectBriefDispatcher;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for {@see StreamTurnFinisher::afterReply()}.
 *
 * Issue #881: ChatHandler now hands the prepared
 * {@see ExtractMemoriesCommand} back to the StreamController in
 * `metadata.extraction_payload` instead of dispatching it itself. This
 * lets the controller fire the dispatch AFTER it has flushed the
 * outgoing assistant message — without that ordering the messenger
 * worker can race the OUT-row insert and write the
 * `extracted_memories` meta to the IN row only, leaving the frontend
 * polling the OUT id forever (no toast in production).
 *
 * The Copilot review of PR #939 flagged that the dispatch + log +
 * swallow contract used to be duplicated between this controller and
 * ChatHandler. Both now go through {@see MemoryExtractionDispatcher},
 * so this test only needs to pin the stream's contribution: pulling
 * the payload out of the metadata array and forwarding a typed command,
 * after the reply is stored and never for an incognito turn.
 *
 * The behaviour pinned here:
 *   - Forwards the typed payload to the dispatcher exactly once.
 *   - No-op when the payload is missing or has the wrong type (the
 *     skip path inside ChatHandler returns null for widgets / disabled
 *     users, and we must not invent a dispatch out of thin air).
 *
 * Bus-failure swallowing is covered by
 * {@see \App\Tests\Unit\Service\MemoryExtractionDispatcherTest}.
 */
final class StreamDeferredMemoryDispatchTest extends TestCase
{
    private const CALLER = 7;

    private MemoryExtractionDispatcher&MockObject $memoryExtractionDispatcher;
    private StreamTurnFinisher $finisher;

    protected function setUp(): void
    {
        $this->memoryExtractionDispatcher = $this->createMock(MemoryExtractionDispatcher::class);

        $this->finisher = $this->finisher($this->memoryExtractionDispatcher, $this->createStub(ProjectBriefDispatcher::class));
    }

    public function testDispatchesExtractionPayloadOnce(): void
    {
        $command = new ExtractMemoriesCommand(
            messageId: 99,
            userId: 7,
            aiResponse: 'reply text',
            threadSnapshot: [['role' => 'user', 'content' => 'hi']],
            relevantMemories: [],
        );

        $this->memoryExtractionDispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->with($this->identicalTo($command));

        $this->invokeDispatch(['extraction_payload' => $command]);
    }

    public function testIgnoresMissingPayload(): void
    {
        $this->memoryExtractionDispatcher->expects($this->never())->method('dispatch');

        $this->invokeDispatch([]);
    }

    public function testIgnoresNullPayload(): void
    {
        $this->memoryExtractionDispatcher->expects($this->never())->method('dispatch');

        $this->invokeDispatch(['extraction_payload' => null]);
    }

    public function testIgnoresWrongTypePayload(): void
    {
        $this->memoryExtractionDispatcher->expects($this->never())->method('dispatch');

        // Defensive: if a future regression starts shipping a serialized
        // array here, we must not blindly forward it to the bus.
        $this->invokeDispatch(['extraction_payload' => ['fake' => 'payload']]);
    }

    public function testIncognitoNeverDispatches(): void
    {
        $command = new ExtractMemoriesCommand(
            messageId: 99,
            userId: 7,
            aiResponse: 'reply text',
            threadSnapshot: [],
            relevantMemories: [],
        );
        $this->memoryExtractionDispatcher->expects($this->never())->method('dispatch');

        $this->finisher->afterReply($this->turn(true), null, ['extraction_payload' => $command], 'reply text');
    }

    public function testAStoredAnswerQueuesTheProjectBrief(): void
    {
        $chat = $this->chatOf(self::CALLER);
        $brief = $this->createMock(ProjectBriefDispatcher::class);
        $brief->expects(self::once())->method('afterAnswer')->with($chat);

        $this->briefFinisher($brief)->afterReply($this->turn(false), $chat, [], 'reply text');
    }

    /** Somebody else's question and its answer teach the project of the owner nothing. */
    public function testAnAnswerInSomebodyElsesChatQueuesNoProjectBrief(): void
    {
        $brief = $this->createMock(ProjectBriefDispatcher::class);
        $brief->expects(self::never())->method('afterAnswer');

        $this->briefFinisher($brief)->afterReply($this->turn(false), $this->chatOf(self::CALLER + 1), [], 'reply text');
    }

    /** Whose words the board takes is decided there; it is told who was answered. */
    public function testTheBoardIsToldWhoWasAnswered(): void
    {
        $chat = $this->chatOf(self::CALLER + 1);
        $board = $this->createMock(ProjectBoardDispatcher::class);
        $board->expects(self::once())->method('afterAnswer')->with($chat, self::CALLER);

        $this->boardFinisher($board)->afterReply($this->turn(false), $chat, [], 'reply text');
    }

    /** The summary reads the chat of its owner, and the person who wrote pays for it. */
    public function testTheSummaryIsReadFromTheOwnersChatAndPaidByThePersonWhoWrote(): void
    {
        $summaries = $this->createMock(ConversationSummaryRefreshDispatcher::class);
        $summaries->expects(self::once())->method('dispatch')->with(self::anything(), self::CALLER + 1, self::CALLER);

        $this->summaryFinisher($summaries)->afterReply($this->turn(false), $this->chatOf(self::CALLER + 1), [], 'reply text');
    }

    public function testATurnHandedToAChatRunLeavesTheBriefToTheRun(): void
    {
        $brief = $this->createMock(ProjectBriefDispatcher::class);
        $brief->expects(self::never())->method('afterAnswer');

        $this->briefFinisher($brief)->afterReply($this->turn(false), $this->chatOf(self::CALLER), [ChatRunDelivery::META => '01RUN'], 'reply text');
    }

    /** The stream may have stopped following the run, so what it has is not the answer. */
    public function testATurnHandedToAChatRunLeavesTheLinkedChannelToTheRun(): void
    {
        $channel = $this->createMock(MessageForwardingService::class);
        $channel->expects(self::never())->method('forwardIfNeeded');

        $this->channelFinisher($channel)->afterReply($this->turn(false), $this->chatOf(self::CALLER), [ChatRunDelivery::META => '01RUN'], 'Let me look.');
    }

    public function testAnAnswerOfTheStreamGoesToTheLinkedChannel(): void
    {
        $chat = $this->chatOf(self::CALLER);
        $channel = $this->createMock(MessageForwardingService::class);
        $channel->expects(self::once())->method('forwardIfNeeded')->with($chat, 'reply text');

        $this->channelFinisher($channel)->afterReply($this->turn(false), $chat, [], 'reply text');
    }

    public function testAnIncognitoTurnNeverQueuesTheProjectBrief(): void
    {
        $brief = $this->createMock(ProjectBriefDispatcher::class);
        $brief->expects(self::never())->method('afterAnswer');

        $this->briefFinisher($brief)->afterReply($this->turn(true), $this->chatOf(self::CALLER), [], 'reply text');
    }

    /**
     * The summary dispatcher also queues the digest pass over the user's
     * other chats. An incognito turn stores no message, so it queues neither,
     * even when it names a chat.
     */
    public function testAnIncognitoTurnNeverQueuesTheSummaryOrDigestPass(): void
    {
        $summaries = $this->createMock(ConversationSummaryRefreshDispatcher::class);
        $summaries->expects(self::never())->method('dispatch');

        $this->summaryFinisher($summaries)->afterReply($this->turn(true), $this->chatOf(self::CALLER), [], 'reply text');
    }

    public function testAStoredAnswerQueuesTheSummaryAndDigestPass(): void
    {
        $summaries = $this->createMock(ConversationSummaryRefreshDispatcher::class);
        $summaries->expects(self::once())->method('dispatch');

        $this->summaryFinisher($summaries)->afterReply($this->turn(false), $this->chatOf(self::CALLER), [], 'reply text');
    }

    private function briefFinisher(ProjectBriefDispatcher $brief): StreamTurnFinisher
    {
        return $this->finisher($this->createStub(MemoryExtractionDispatcher::class), $brief);
    }

    private function summaryFinisher(ConversationSummaryRefreshDispatcher $summaries): StreamTurnFinisher
    {
        return $this->finisher(
            $this->createStub(MemoryExtractionDispatcher::class),
            $this->createStub(ProjectBriefDispatcher::class),
            $summaries,
        );
    }

    private function boardFinisher(ProjectBoardDispatcher $board): StreamTurnFinisher
    {
        return $this->finisher($this->createStub(MemoryExtractionDispatcher::class), $this->createStub(ProjectBriefDispatcher::class), board: $board);
    }

    private function channelFinisher(MessageForwardingService $channel): StreamTurnFinisher
    {
        return $this->finisher(
            $this->createStub(MemoryExtractionDispatcher::class),
            $this->createStub(ProjectBriefDispatcher::class),
            channel: $channel,
        );
    }

    private function finisher(
        MemoryExtractionDispatcher $memory,
        ProjectBriefDispatcher $brief,
        ?ConversationSummaryRefreshDispatcher $summaries = null,
        ?MessageForwardingService $channel = null,
        ?ProjectBoardDispatcher $board = null,
    ): StreamTurnFinisher {
        return new StreamTurnFinisher(
            $this->createStub(EntityManagerInterface::class),
            $memory,
            $summaries ?? $this->createStub(ConversationSummaryRefreshDispatcher::class),
            $channel ?? $this->createStub(MessageForwardingService::class),
            $this->createStub(ChatTitleService::class),
            $brief,
            $board ?? $this->createStub(ProjectBoardDispatcher::class),
        );
    }

    private function chatOf(int $userId): Chat
    {
        return (new Chat())->setUserId($userId);
    }

    private function turn(bool $incognito): StreamTurnRequest
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::CALLER);

        return new StreamTurnRequest(
            caller: new StreamCaller($user, 'en'),
            chatId: $incognito ? null : '7',
            trackId: '4242',
            input: new StreamUserInput('Hello'),
            options: new StreamTurnOptions(),
            incognito: $incognito,
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function invokeDispatch(array $metadata): void
    {
        $this->finisher->afterReply($this->turn(false), null, $metadata, 'reply text');
    }
}
