<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\ComputeRun;
use App\Repository\ComputeRunRepository;
use App\Service\Chat\Loop\ChatRunCode;
use App\Service\Chat\Loop\ChatRunCodeStop;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Compute\ComputeClient;
use App\Service\Compute\ComputeWorkspaceService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ChatRunCodeStopTest extends TestCase
{
    private const USER = 7;
    private const INCOMING = 40;
    private const REPLY = 41;

    public function testAStoppedRunEndsTheScriptItIsWaitingFor(): void
    {
        $scripts = $this->createMock(ComputeRunRepository::class);
        $scripts->expects(self::once())->method('findRunningOfMessages')
            ->with(self::USER, ChatRunCode::INVOKED_VIA, [self::REPLY, self::INCOMING])
            ->willReturn([$this->script('run-a'), $this->script('run-b')]);
        $ended = [];
        $sandbox = $this->createMock(ComputeClient::class);
        $sandbox->expects(self::exactly(2))->method('cancel')
            ->willReturnCallback(static function (string $owner, string $runId) use (&$ended): void {
                $ended[] = [$owner, $runId];
            });

        $asked = (new ChatRunCodeStop($scripts, $sandbox, $this->createStub(LoggerInterface::class)))->stop($this->state());

        self::assertSame(2, $asked);
        $owner = ComputeWorkspaceService::ownerString(self::USER);
        self::assertSame([[$owner, 'run-a'], [$owner, 'run-b']], $ended);
    }

    public function testARunWithNoScriptAsksTheSandboxNothing(): void
    {
        $scripts = $this->createStub(ComputeRunRepository::class);
        $scripts->method('findRunningOfMessages')->willReturn([]);
        $sandbox = $this->createMock(ComputeClient::class);
        $sandbox->expects(self::never())->method('cancel');

        self::assertSame(0, (new ChatRunCodeStop($scripts, $sandbox, $this->createStub(LoggerInterface::class)))->stop($this->state()));
    }

    public function testASandboxThatDoesNotAnswerDoesNotBreakTheStop(): void
    {
        $scripts = $this->createStub(ComputeRunRepository::class);
        $scripts->method('findRunningOfMessages')->willReturn([$this->script('run-a'), $this->script('run-b')]);
        $sandbox = $this->createStub(ComputeClient::class);
        $sandbox->method('cancel')->willReturnCallback(static function (string $owner, string $runId): void {
            if ('run-a' === $runId) {
                throw new \RuntimeException('sandbox is away');
            }
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        self::assertSame(1, (new ChatRunCodeStop($scripts, $sandbox, $logger))->stop($this->state()));
    }

    public function testARunWithoutAReplyYetLooksUnderTheMessageThatStartedIt(): void
    {
        $scripts = $this->createMock(ComputeRunRepository::class);
        $scripts->expects(self::once())->method('findRunningOfMessages')
            ->with(self::USER, ChatRunCode::INVOKED_VIA, [self::INCOMING])
            ->willReturn([]);
        $state = $this->state();
        $state->replyMessageId = null;

        (new ChatRunCodeStop($scripts, $this->createStub(ComputeClient::class), $this->createStub(LoggerInterface::class)))->stop($state);
    }

    private function script(string $runId): ComputeRun
    {
        return new ComputeRun(self::USER, $runId, ChatRunCode::INVOKED_VIA, 'python', 'python', []);
    }

    private function state(): ChatRunState
    {
        $state = new ChatRunState('run-1', self::USER, 3, self::INCOMING, null, null, 'en', '', [], 1);
        $state->replyMessageId = self::REPLY;

        return $state;
    }
}
