<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Approval;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Service\Tool\UnapprovedTaskRun;
use App\Tests\Support\ApprovalsTranslator;
use App\Tests\Support\ToolGateDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnapprovedTaskRunTest extends TestCase
{
    use ToolGateDoubles;

    private const OWNER = 7;
    private const RUN = 44;
    private const SNAPSHOT = ['cards' => [['nodeId' => 'n1', 'state' => 'done']]];

    /**
     * @return iterable<string, array{'rejected'|'expired', string, string}>
     */
    public static function endings(): iterable
    {
        yield 'rejected, English' => ['rejected', 'en', 'The step was rejected. Nothing was sent.'];
        yield 'rejected, German' => ['rejected', 'de', 'Der Schritt wurde abgelehnt. Es wurde nichts gesendet.'];
        yield 'expired, English' => ['expired', 'en', 'Nobody approved in time'];
        yield 'expired, German' => ['expired', 'de', 'Niemand hat rechtzeitig freigegeben'];
    }

    /**
     * @param 'rejected'|'expired' $ending
     */
    #[DataProvider('endings')]
    public function testTheWaitingRunFailsWithTheReasonInTheOwnersLanguage(string $ending, string $locale, string $sentence): void
    {
        $run = $this->waitingRun();
        $task = new SavedTask(self::OWNER, 1, 'Weekly digest');

        $this->service($run, $task, $locale)->{$ending}($this->approval('task_run:'.self::RUN.':n2'));

        self::assertSame(SavedTaskRun::STATUS_FAILED, $run->getStatus());
        self::assertSame($sentence, $run->getError());
        self::assertNull($run->getWaitingNode());
        self::assertSame(1, $task->getConsecutiveFailures());
        self::assertSame(15, $run->getMessageId(), 'the run still points at its message');
        self::assertSame(self::SNAPSHOT, $run->getPlanSnapshot(), 'the steps before the pause stay readable');
    }

    public function testAnApprovalOfAChatMessageLeavesEveryRunAlone(): void
    {
        $run = $this->waitingRun();
        $task = new SavedTask(self::OWNER, 1, 'Weekly digest');

        // The message id equals the run id on purpose.
        $this->service($run, $task)->rejected($this->approval('chat:'.self::RUN));

        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $run->getStatus());
        self::assertSame(0, $task->getConsecutiveFailures());
    }

    public function testARunThatNoLongerWaitsKeepsItsOutcome(): void
    {
        $run = $this->waitingRun()->markCompleted(15, self::SNAPSHOT);
        $task = new SavedTask(self::OWNER, 1, 'Weekly digest');

        $this->service($run, $task)->rejected($this->approval('task_run:'.self::RUN.':n2'));

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus());
        self::assertSame(0, $task->getConsecutiveFailures());
    }

    public function testARunAnotherRequestJustEndedIsNotCountedTwice(): void
    {
        $run = $this->waitingRun();
        $task = new SavedTask(self::OWNER, 1, 'Weekly digest');

        $this->service($run, $task, stillWaiting: false)->rejected($this->approval('task_run:'.self::RUN.':n2'));

        self::assertSame(0, $task->getConsecutiveFailures());
    }

    private function waitingRun(): SavedTaskRun
    {
        return (new SavedTaskRun(9, 'schedule'))->markWaitingApproval('n2', 15, self::SNAPSHOT);
    }

    private function approval(string $requestedBy): Approval
    {
        return new Approval(self::OWNER, $requestedBy, 'mcp:1:create', 'write', time() + 3600);
    }

    private function service(SavedTaskRun $run, SavedTask $task, string $locale = 'en', bool $stillWaiting = true): UnapprovedTaskRun
    {
        $runs = $this->createStub(SavedTaskRunRepository::class);
        $runs->method('find')->willReturnCallback(static fn (int $id): ?SavedTaskRun => self::RUN === $id ? $run : null);
        $runs->method('failIfWaiting')->willReturn($stillWaiting);
        $tasks = $this->createStub(SavedTaskRepository::class);
        $tasks->method('find')->willReturnCallback(static fn (int $id): ?SavedTask => 9 === $id ? $task : null);

        return new UnapprovedTaskRun($runs, $tasks, $this->accountsSpeaking($locale, self::OWNER), ApprovalsTranslator::create());
    }
}
