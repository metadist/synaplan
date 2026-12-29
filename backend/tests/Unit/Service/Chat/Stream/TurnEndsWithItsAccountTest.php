<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\Message;
use App\Entity\User;
use App\Repository\SharedChatRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Stream\ContinuationSeam;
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
use App\Service\ModelConfigService;
use App\Service\Realtime\SseWriter;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * An account can be deleted while an answer is written for it. What it asked
 * is gone by then, so the turn ends with it: nothing more is stored under its
 * name, neither an answer nor an error message, and nobody is alarmed.
 */
#[AllowMockObjectsWithoutExpectations]
final class TurnEndsWithItsAccountTest extends TestCase
{
    private EntityManagerInterface&MockObject $em;
    private ChatErrorNotifier&MockObject $notifier;
    private SharedChatRepository&MockObject $rows;
    private bool $accountExists = false;
    private StreamFailureReporter $failures;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->notifier = $this->createMock(ChatErrorNotifier::class);
        $users = $this->createStub(UserRepository::class);
        $users->method('exists')->willReturnCallback(fn (): bool => $this->accountExists);
        $this->rows = $this->createMock(SharedChatRepository::class);
        $this->failures = new StreamFailureReporter(
            $this->em,
            $this->createStub(ChatErrorPresenter::class),
            $this->notifier,
            $this->createStub(AuthorizationCheckerInterface::class),
            $this->createStub(ModelConfigService::class),
            new StreamMessageMeta(new NullLogger()),
            new NullLogger(),
            $users,
            $this->rows,
        );
    }

    public function testATurnOfAnAccountThatIsThereGoesOn(): void
    {
        $this->accountExists = true;
        $this->em->expects(self::never())->method('flush');
        $this->rows->expects(self::never())->method('forget');
        $state = $this->state();

        $ended = null;
        $frames = $this->frames(function (SseWriter $sse) use ($state, &$ended): void {
            $ended = $this->failures->endedWithItsAccount($sse, $this->turn(), $state);
        });

        self::assertFalse($ended);
        self::assertSame([], $frames);
        self::assertSame('processing', $state->incoming()->getStatus());
    }

    public function testTheQuestionIsClosedAndTheCallerIsToldOnce(): void
    {
        $this->em->expects(self::once())->method('flush');
        $this->em->expects(self::never())->method('persist');
        $state = $this->state();

        $ended = null;
        $frames = $this->frames(function (SseWriter $sse) use ($state, &$ended): void {
            $ended = $this->failures->endedWithItsAccount($sse, $this->turn(), $state);
        });

        self::assertTrue($ended);
        self::assertSame('unanswered', $state->incoming()->getStatus());
        self::assertSame([['status' => 'error', 'error' => 'Chat not found or access denied', 'trackId' => '4242']], $frames);
    }

    public function testAnAnswerThatWasContinuedIsWholeAgain(): void
    {
        $state = $this->state();
        $state->seam = new ContinuationSeam('The niche is two met');
        $state->continued = (new Message())->setDirection('OUT')->setText($state->seam->kept);

        $this->frames(function (SseWriter $sse) use ($state): void {
            $this->failures->endedWithItsAccount($sse, $this->turn(), $state);
        });

        self::assertSame('The niche is two met', $state->continued->getText(), 'the rest is not added, and the last word is back');
    }

    public function testAFailureOfSuchATurnLeavesNoErrorMessage(): void
    {
        $this->em->expects(self::never())->method('persist');
        $this->notifier->expects(self::never())->method('notify');
        $state = $this->state();

        $messageId = 0;
        $frames = $this->frames(function (SseWriter $sse) use ($state, &$messageId): void {
            $messageId = $this->failures->reportException($sse, $this->turn(), $state, new \RuntimeException('SQLSTATE[23000]: a row of the account is missing'));
            $this->failures->reportBufferedException($sse, $this->turn(), $state, new \RuntimeException('SQLSTATE[23000]'));
        });

        self::assertNull($messageId);
        self::assertStringNotContainsString('SQLSTATE', (string) json_encode($frames));
        self::assertSame(['error', 'error'], array_column($frames, 'status'));
    }

    public function testAQuestionThatCanNoLongerBeClosedDoesNotBreakTheEnd(): void
    {
        $this->em->method('flush')->willThrowException(new \RuntimeException('The EntityManager is closed.'));
        $this->rows->expects(self::once())->method('forget');

        $ended = null;
        $frames = $this->frames(function (SseWriter $sse) use (&$ended): void {
            $ended = $this->failures->endedWithItsAccount($sse, $this->turn(), $this->state());
        });

        self::assertTrue($ended);
        self::assertCount(1, $frames);
    }

    private function turn(): StreamTurnRequest
    {
        return new StreamTurnRequest(
            caller: new StreamCaller(new User(), 'en'),
            chatId: '3',
            trackId: '4242',
            input: new StreamUserInput('How wide is the niche?'),
            options: new StreamTurnOptions(),
            incognito: false,
        );
    }

    private function state(): StreamTurnState
    {
        $state = new StreamTurnState($this->turn(), new PerfTimer(), ['id' => 7, 'name' => 'claude-haiku-5-5', 'provider' => 'anthropic']);
        $state->incoming = (new Message())->setDirection('IN')->setText('Message deleted')->setStatus('processing');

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
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode(substr($frame, 6), true, 512, \JSON_THROW_ON_ERROR);
                $frames[] = $decoded;
            }
        }

        return $frames;
    }
}
