<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Repository\ApprovalRepository;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunCheck;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunMediaWait;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Chat\Loop\ChatRunUnitHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * A page with no stream open learns that a run ended from its row, then
 * reads the chat again. The answer must be in the chat by then, or the page
 * shows an empty answer until it is reloaded ("Keep going" did that).
 */
final class ChatRunSettleTest extends TestCase
{
    /** @var list<string> */
    private array $order = [];

    public function testTheAnswerIsInTheChatBeforeTheRowSaysTheRunEnded(): void
    {
        $this->handler()->settle($this->ended());

        self::assertSame(['answer posted', 'row synced'], $this->order);
    }

    public function testTheRowStillSaysTheRunEndedWhenPostingTheAnswerFails(): void
    {
        $this->handler(failToPost: true)->settle($this->ended());

        self::assertSame(['row synced'], $this->order, 'a run whose post failed must not look as if it still worked');
    }

    private function ended(): ChatRunState
    {
        $state = new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', 7, 11, 5, 'anthropic', 'm', 'en', '', [], 1);
        $state->finish(ChatRunEnd::Finished, 'The answer.');

        return $state;
    }

    private function handler(bool $failToPost = false): ChatRunUnitHandler
    {
        $records = $this->createStub(ChatRunRecords::class);
        $records->method('sync')->willReturnCallback(function (): void {
            $this->order[] = 'row synced';
        });
        $delivery = $this->createStub(ChatRunDelivery::class);
        $delivery->method('deliver')->willReturnCallback(function () use ($failToPost): bool {
            if ($failToPost) {
                throw new \RuntimeException('The database went away.');
            }
            $this->order[] = 'answer posted';

            return true;
        });

        return new ChatRunUnitHandler(
            $this->createStub(ChatRunStep::class),
            $this->createStub(ChatRunCheck::class),
            $records,
            $delivery,
            new ChatRunApprovals($this->createStub(ApprovalRepository::class), new MockClock()),
            new NullLogger(),
            $this->createStub(ChatRunMediaWait::class),
        );
    }
}
