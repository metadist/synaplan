<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Approval;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;
use App\Service\Email\InternalEmailService;
use App\Service\Multitask\TaskPlanStore;
use App\Service\SavedTask\SavedTaskResumeReply;
use App\Service\Tool\UnapprovedTaskRun;
use App\Tests\Support\ApprovalsTranslator;
use App\Tests\Support\PausedRunDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class UnapprovedTaskRunTest extends TestCase
{
    use PausedRunDoubles;

    private const OWNER = 7;
    private const RUN = 44;
    private const SNAPSHOT = ['cards' => [['nodeId' => 'n1', 'state' => 'done']]];

    /** @var list<string> */
    private array $said = [];

    private ?LockFactory $locks = null;

    private (InternalEmailService&MockObject)|null $mail = null;

    /**
     * @return iterable<string, array{'rejected'|'expired', string, string}>
     */
    public static function endings(): iterable
    {
        yield 'rejected, English' => ['rejected', 'en', 'The step was rejected, so it did not run.'];
        yield 'rejected, German' => ['rejected', 'de', 'Der Schritt wurde abgelehnt und deshalb nicht ausgeführt.'];
        yield 'expired, English' => ['expired', 'en', 'Nobody approved in time, so the step did not run.'];
        yield 'expired, German' => ['expired', 'de', 'Niemand hat rechtzeitig freigegeben, deshalb wurde der Schritt nicht ausgeführt.'];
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
        self::assertSame([$sentence], $this->said, 'the chat says it too');
    }

    /**
     * @return iterable<string, array{int, bool, int}>
     */
    public static function failuresInARow(): iterable
    {
        yield 'the second one' => [1, true, 0];
        yield 'the third one pauses the task' => [2, true, 1];
        yield 'its owner turned the task off before' => [2, false, 0];
    }

    #[DataProvider('failuresInARow')]
    public function testTheOwnerHearsThatTheTaskIsPaused(int $before, bool $enabled, int $mails): void
    {
        $task = new SavedTask(self::OWNER, 1, 'Weekly digest');
        for ($i = 0; $i < $before; ++$i) {
            $task->recordFailure();
        }
        $task->setEnabled($enabled);
        $this->mail = $this->createMock(InternalEmailService::class);
        $this->mail->expects(self::exactly($mails))->method('sendTaskResultEmail')
            ->with(self::anything(), 'Saved Task paused: Weekly digest', self::stringContains('The step was rejected, so it did not run.'));

        $this->service($this->waitingRun(), $task)->rejected($this->approval('task_run:'.self::RUN.':n2'));

        // A run that ends on a task that is off does not count towards the automatic pause (#4132).
        self::assertSame($enabled ? $before + 1 : $before, $task->getConsecutiveFailures());
        self::assertSame($enabled && SavedTask::AUTO_PAUSE_AFTER === $before + 1, $task->isAutoPaused());
    }

    /** The worker that has the run takes the answer up when it is done. */
    public function testARunAnotherWorkerTakesFurtherIsLeftToIt(): void
    {
        $run = $this->waitingRun();
        $task = new SavedTask(self::OWNER, 1, 'Weekly digest');
        $this->locks = new LockFactory(new InMemoryStore());
        $lock = $this->locks->createLock('saved-task-run-'.self::RUN);
        $lock->acquire();

        $this->service($run, $task)->rejected($this->approval('task_run:'.self::RUN.':n2'));

        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $run->getStatus());
        self::assertSame([], $this->said);
        $lock->release();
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

    private function waitingRun(): SavedTaskRun
    {
        return (new SavedTaskRun(9, 'schedule'))->markWaitingApproval('n2', 15, self::SNAPSHOT);
    }

    private function approval(string $requestedBy): Approval
    {
        return new Approval(self::OWNER, $requestedBy, 'mcp:1:create', 'write', time() + 3600);
    }

    private function service(SavedTaskRun $run, SavedTask $task, string $locale = 'en'): UnapprovedTaskRun
    {
        $runs = $this->createStub(SavedTaskRunRepository::class);
        $runs->method('find')->willReturnCallback(static fn (int $id): ?SavedTaskRun => self::RUN === $id ? $run : null);
        $tasks = $this->createStub(SavedTaskRepository::class);
        $tasks->method('find')->willReturnCallback(static fn (int $id): ?SavedTask => 9 === $id ? $task : null);

        $owner = (new User())->setMail('ada@example.org');
        $owner->setUserDetails(['language' => $locale]);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(static fn (int $id): ?User => self::OWNER === $id ? $owner : null);
        $approvals = $this->createStub(ApprovalRepository::class);
        $plans = $this->createStub(TaskPlanStore::class);
        $reply = $this->createStub(SavedTaskResumeReply::class);
        $reply->method('postFailedStep')->willReturnCallback(function (SavedTask $task, SavedTaskRun $run, string $sentence): void {
            $this->said[] = $sentence;
        });

        return new UnapprovedTaskRun($runs, $tasks, $users, ApprovalsTranslator::create(), $this->pausedRunOn($runs, $approvals, $plans, $this->locks), $this->runOutcomeOn($runs, $tasks, $users, $approvals, $plans, $this->mail), $reply);
    }
}
