<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\AI\Exception\ChatFailureReason;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\SharedChatRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamFailureReporter;
use App\Service\Chat\Stream\StreamMessageMeta;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamTurnState;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Message\ChatErrorNotifier;
use App\Service\Message\ChatErrorPresenter;
use App\Service\Message\ChatErrorView;
use App\Service\ModelConfigService;
use App\Service\Realtime\SseWriter;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * A "Continue response" that fails leaves the chat as it was. An error reply
 * became the last message of the chat, and the button is offered under the
 * last answer only: one provider hiccup ended the offer for good, while the
 * error sentence was glued onto the answer on screen.
 */
final class FailedContinuationReportTest extends TestCase
{
    private EntityManagerInterface&MockObject $em;
    private StreamFailureReporter $failures;

    protected function setUp(): void
    {
        $view = new ChatErrorView(ChatFailureReason::RateLimited, 'The provider is busy. Try again.', null, true, 'HTTP 429');
        $presenter = $this->createStub(ChatErrorPresenter::class);
        $presenter->method('presentFromResult')->willReturn($view);

        $this->em = $this->createMock(EntityManagerInterface::class);
        $users = $this->createStub(UserRepository::class);
        $users->method('exists')->willReturn(true);
        $this->failures = new StreamFailureReporter(
            $this->em,
            $presenter,
            $this->createStub(ChatErrorNotifier::class),
            $this->createStub(AuthorizationCheckerInterface::class),
            $this->createStub(ModelConfigService::class),
            new StreamMessageMeta(new NullLogger()),
            new NullLogger(),
            $users,
            $this->createStub(SharedChatRepository::class),
        );
    }

    public function testAFailedResultOnlySendsTheError(): void
    {
        $this->em->expects(self::never())->method('persist');
        $turn = $this->turn();
        $state = $this->continuing($turn);

        $frames = $this->frames(fn (SseWriter $sse) => $this->failures->reportFailedResult($sse, $turn, $state, ['success' => false, 'error' => 'HTTP 429']));

        self::assertCount(1, $frames, 'no chunk with the error sentence, and no complete');
        $this->assertErrorOfTheTurn($frames[0]);
        $this->assertRequestStaysHidden($state);
    }

    public function testAnExceptionOnlySendsTheError(): void
    {
        $this->em->expects(self::never())->method('persist');
        $turn = $this->turn();
        $state = $this->continuing($turn);

        $messageId = null;
        $frames = $this->frames(function (SseWriter $sse) use ($turn, $state, &$messageId): void {
            $messageId = $this->failures->reportException($sse, $turn, $state, new \RuntimeException('HTTP 429'));
        });

        self::assertNull($messageId);
        self::assertCount(1, $frames);
        $this->assertErrorOfTheTurn($frames[0]);
        $this->assertRequestStaysHidden($state);
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function assertErrorOfTheTurn(array $frame): void
    {
        self::assertSame('error', $frame['status']);
        self::assertSame('The provider is busy. Try again.', $frame['error']);
        self::assertSame('rate_limited', $frame['errorReason']);
        self::assertSame('anthropic', $frame['provider']);
        self::assertArrayNotHasKey('messageId', $frame);
    }

    private function assertRequestStaysHidden(StreamTurnState $state): void
    {
        self::assertTrue($state->incoming()->isContinuationRequest(), 'retopiced, the hidden request left the filters that hide it');
        self::assertSame(Message::STATUS_HIDDEN, $state->incoming()->getStatus());
    }

    private function turn(): StreamTurnRequest
    {
        return new StreamTurnRequest(
            caller: new StreamCaller(new User(), 'en'),
            chatId: '3',
            trackId: '4242',
            input: new StreamUserInput('', continueMessageId: '11'),
            options: new StreamTurnOptions(),
            incognito: false,
        );
    }

    private function continuing(StreamTurnRequest $turn): StreamTurnState
    {
        $state = new StreamTurnState($turn, new PerfTimer(), ['id' => 7, 'name' => 'claude-haiku-5-5', 'provider' => 'anthropic']);
        $state->continued = (new Message())->setDirection('OUT')->setText('First half, ')->setStatus('complete');
        $state->incoming = (new Message())->setDirection('IN')->setTopic(Message::CONTINUE_TOPIC)->setStatus(Message::STATUS_HIDDEN);

        return $state;
    }

    /**
     * @param \Closure(SseWriter): void $report
     *
     * @return list<array<string, mixed>> the SSE frames the report wrote
     */
    private function frames(\Closure $report): array
    {
        ob_start();
        try {
            $sse = new SseWriter(captureMode: true);
            $sse->open();
            $report($sse);
        } finally {
            $raw = (string) ob_get_clean();
        }

        $frames = [];
        foreach (preg_split("/\n\n+/", trim($raw)) ?: [] as $frame) {
            if (str_starts_with($frame, 'data: ')) {
                $frames[] = json_decode(substr($frame, 6), true);
            }
        }

        return $frames;
    }
}
