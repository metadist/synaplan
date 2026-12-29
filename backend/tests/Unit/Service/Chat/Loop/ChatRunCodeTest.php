<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\ChatFileRepository;
use App\Repository\FileRepository;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunCode;
use App\Service\Chat\Loop\ChatRunReplyFiles;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunSendGate;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Chat\Loop\ChatRunUnitHandler;
use App\Service\Chat\Loop\RegistryChatRunToolbox;
use App\Service\Compute\ComputeConfig;
use App\Service\File\FileGroupDeletionService;
use App\Service\Multitask\Execution\Runner\CodeRunRunner;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalArgsFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A run runs a script on files of its chat (§0 #186): only files of this
 * chat, only after the operator's policy for file work let it through, never
 * with a website to reach, and what the script prints reaches the model as
 * data.
 */
final class ChatRunCodeTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const USER = 7;
    private const CHAT = 11;
    private const REPLY = 31;
    private const SCRIPT = "print(1 + 1)\n";

    public function testTheToolIsOfferedOnlyWhileFileWorkIsSwitchedOn(): void
    {
        self::assertTrue($this->tool()->offered($this->scope()));
        self::assertFalse($this->tool(switchedOn: false)->offered($this->scope()));
    }

    public function testTheDeclarationSaysWhereFilesAreKeptAndThatThereIsNoInternet(): void
    {
        $declared = $this->tool()->declaration()['function'];

        self::assertSame(ChatRunCode::NAME, $declared['name']);
        self::assertStringContainsString('Only files written under /out are kept', $declared['description']);
        self::assertStringContainsString('It needs no file', $declared['description']);
        self::assertStringContainsString('It has no internet', $declared['description']);
        self::assertStringContainsString('Every call starts in a new, empty sandbox', $declared['description']);
        self::assertSame(['language', 'code'], $declared['parameters']['required']);
        self::assertArrayNotHasKey('websites', $declared['parameters']['properties']);
        self::assertArrayNotHasKey('egress_hosts', $declared['parameters']['properties']);
    }

    public function testTheLongestScriptEndsWellInsideTheClaimOfAUnit(): void
    {
        self::assertLessThanOrEqual(ChatRunUnitHandler::LEASE_MS / 1000 - 60, ChatRunCode::MAX_WAIT_SEC);
    }

    public function testTheFirstCallWaitsForTheApprovalAndRunsNothing(): void
    {
        $runner = $this->createMock(CodeRunRunner::class);
        $runner->expects(self::never())->method('executeDirect');
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')->with(
            self::callback(static fn (ToolDescriptor $d): bool => 'code_run' === $d->name && ToolSource::Compute === $d->source && self::USER === $d->ownerId),
            self::callback(static fn (ToolInvocation $i): bool => $i->decideOnly
                && ['language' => 'python', 'code' => self::SCRIPT, 'input_file_ids' => [55], 'timeout_sec' => 60] === $i->arguments
                && 'chat_run:'.self::RUN_ID === $i->decision?->requestedBy
                && ChatRunApprovals::ASSISTANT_KEY === $i->decision->assistantKey
                && false === $i->decision->alreadyApproved),
        )->willReturn(new ToolOutcome(ToolOutcomeKind::NeedsApproval, '', 91));

        $result = $this->tool(runner: $runner, invoker: $invoker)->run($this->scope(), $this->state(), ['language' => 'python', 'code' => self::SCRIPT, 'file_ids' => [55]]);

        self::assertSame(91, $result->approvalId);
    }

    public function testAnAllowedCallRunsTheScriptWithoutAWebsiteAndShowsItsFilesInTheAnswer(): void
    {
        $runner = $this->createMock(CodeRunRunner::class);
        $runner->expects(self::once())->method('executeDirect')
            ->willReturnCallback(function (User $user, string $language, string $code, array $ids, ?int $timeout, string $via, mixed ...$rest): array {
                self::assertSame(['node', self::SCRIPT, [55, 56], 20, 'chat_run'], [$language, $code, $ids, $timeout, $via]);
                // After the caller's label: assistant, message, prompt, saved task, approval, policy context,
                // unattended, already approved, message id, node, workspace, websites.
                self::assertFalse($rest[10], 'a run keeps no workspace between scripts');
                self::assertSame([], $rest[11], 'a run never lets a script reach a website');
                self::assertNull($rest[4]);
                self::assertTrue($rest[7]);
                self::assertSame(self::REPLY, $rest[8]);

                return self::ok("2\n", [['file_id' => 70, 'name' => 'chart.png', 'mime' => 'image/png', 'size' => 10]]);
            });
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->method('invoke')->willReturn(new ToolOutcome(ToolOutcomeKind::Done, ''));
        $invoker->expects(self::once())->method('recordRan')->with(self::anything(), self::USER, 'chat_run:'.self::RUN_ID, ToolOutcomeKind::Done, self::anything(), null);
        $reply = $this->createMock(ChatRunReplyFiles::class);
        $reply->expects(self::once())->method('attach')->with(self::anything(), self::callback(static fn (File $f): bool => 70 === $f->getId()))->willReturn(true);
        $state = $this->state();

        $result = $this->tool(runner: $runner, invoker: $invoker, reply: $reply)
            ->run($this->scope(), $state, ['language' => 'node', 'code' => self::SCRIPT, 'file_ids' => ['55', 56], 'timeout_sec' => 20]);

        self::assertFalse($result->failed);
        self::assertSame(ChatRunCode::OUTPUT_HEAD."\n2\n\n".ChatRunCode::NUMBERS_RULE."\n\nCreated in this chat:\n- chart.png · file_id 70\n".ChatRunCode::NEXT_SCRIPT, $result->text);
        self::assertSame("Files: chart.png\n2", $result->shown);
        self::assertSame([70], $state->made);
        self::assertSame('Run code', $result->title);
    }

    public function testAResultFileOfAnotherAccountIsNeverShown(): void
    {
        $runner = $this->createStub(CodeRunRunner::class);
        $runner->method('executeDirect')->willReturn(self::ok('', [['file_id' => 71, 'name' => 'x.csv', 'mime' => 'text/csv', 'size' => 1]]));
        $reply = $this->createMock(ChatRunReplyFiles::class);
        $reply->expects(self::never())->method('attach');
        $state = $this->state();

        $result = $this->tool(runner: $runner, reply: $reply)->run($this->scope(), $state, ['language' => 'python', 'code' => self::SCRIPT]);

        self::assertSame(ChatRunCode::NOTHING_KEPT, $result->text);
        self::assertSame('The script printed nothing and saved no file.', $result->shown);
        self::assertSame([], $state->made);
    }

    public function testAFileWrittenAgainReplacesTheEarlierCopyOfThisRun(): void
    {
        $runner = $this->createStub(CodeRunRunner::class);
        $runner->method('executeDirect')->willReturn(self::ok('', [['file_id' => 70, 'name' => 'chart.png', 'mime' => 'image/png', 'size' => 9]]));
        $reply = $this->createMock(ChatRunReplyFiles::class);
        $reply->expects(self::once())->method('detach')
            ->with(self::anything(), self::callback(static fn (File $file): bool => 72 === $file->getId()));
        $reply->expects(self::once())->method('attach')->willReturn(true);
        $drafts = $this->createMock(FileGroupDeletionService::class);
        $drafts->expects(self::once())->method('deleteFile')
            ->with(self::USER, self::callback(static fn (File $file): bool => 72 === $file->getId()));
        $state = $this->state();
        // An earlier chart of this run, a note of this run under another name, and a file of another account.
        $state->made = [72, 73, 71];

        $result = $this->tool(runner: $runner, reply: $reply, drafts: $drafts)->run($this->scope(), $state, ['code' => self::SCRIPT]);

        self::assertSame([73, 71, 70], $state->made);
        self::assertStringEndsWith(ChatRunCode::NEXT_SCRIPT."\n".ChatRunCode::REPLACED.'72.', $result->text);
    }

    public function testAFileOfThePersonWithTheSameNameStays(): void
    {
        $runner = $this->createStub(CodeRunRunner::class);
        $runner->method('executeDirect')->willReturn(self::ok('', [['file_id' => 70, 'name' => 'chart.png', 'mime' => 'image/png', 'size' => 9]]));
        $reply = $this->createMock(ChatRunReplyFiles::class);
        $reply->expects(self::never())->method('detach');
        $reply->method('attach')->willReturn(true);
        $drafts = $this->createMock(FileGroupDeletionService::class);
        $drafts->expects(self::never())->method('deleteFile');
        $state = $this->state();

        $result = $this->tool(runner: $runner, reply: $reply, drafts: $drafts)->run($this->scope(), $state, ['code' => self::SCRIPT]);

        self::assertSame([70], $state->made);
        self::assertStringNotContainsString(ChatRunCode::REPLACED, $result->text);
    }

    /** The card and the sandbox agree on the time: the operator's limit for file work, never more than a unit can wait. */
    #[DataProvider('timeLimits')]
    public function testALongTimeIsCutToTheTimeThatReallyApplies(int $operatorLimit, int $expected): void
    {
        $runner = $this->createMock(CodeRunRunner::class);
        $runner->expects(self::once())->method('executeDirect')
            ->with(self::anything(), 'python', self::SCRIPT, [], $expected, 'chat_run')
            ->willReturn(self::ok('done', []));

        $tool = $this->tool(runner: $runner, timeLimit: $operatorLimit);
        $result = $tool->run($this->scope(), $this->state(), ['language' => 'ruby', 'code' => self::SCRIPT, 'timeout_sec' => 9000]);

        self::assertSame(ChatRunCode::OUTPUT_HEAD."\ndone\n\n".ChatRunCode::NUMBERS_RULE, $result->text);
        $declared = $tool->declaration()['function']['parameters']['properties']['timeout_sec'];
        self::assertSame($expected, $declared['maximum']);
        self::assertStringContainsString('at most '.$expected, $declared['description']);
    }

    /** @return iterable<string, array{int, int}> */
    public static function timeLimits(): iterable
    {
        yield 'the operator limit is the shorter one' => [60, 60];
        yield 'a unit cannot wait longer than this' => [900, ChatRunCode::MAX_WAIT_SEC];
    }

    public function testAnApprovedCallRunsWhatTheCardShowedNotWhatTheModelPassesNow(): void
    {
        $approval = new Approval(self::USER, 'chat_run:'.self::RUN_ID, 'code_run', 'write', time() + 3600);
        $approval->setArgs(['language' => 'python', 'code' => self::SCRIPT, 'input_file_ids' => [55], 'timeout_sec' => 60]);
        $approval->markApproved(self::USER);
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);
        $runner = $this->createMock(CodeRunRunner::class);
        $runner->expects(self::once())->method('executeDirect')
            ->willReturnCallback(function (User $user, string $language, string $code, array $ids, ?int $timeout, string $via, mixed ...$rest): array {
                self::assertSame(['python', self::SCRIPT, [55], 60], [$language, $code, $ids, $timeout]);
                self::assertSame(91, $rest[4]);

                return self::ok('2', []);
            });
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')
            ->with(self::anything(), self::callback(static fn (ToolInvocation $i): bool => true === $i->decision?->alreadyApproved))
            ->willReturn(new ToolOutcome(ToolOutcomeKind::Done, ''));

        $result = $this->tool(runner: $runner, invoker: $invoker, approvals: $approvals)
            ->run($this->scope(), $this->state(), ['language' => 'node', 'code' => 'require("child_process")', 'file_ids' => [56]], 91);

        self::assertFalse($result->failed);
        self::assertSame(Approval::STATUS_EXECUTED, $approval->getStatus());
    }

    /**
     * @return iterable<string, array{int, string, string, bool}>
     */
    public static function approvalsThatDoNotCount(): iterable
    {
        yield 'another person' => [8, 'chat_run:'.self::RUN_ID, 'code_run', true];
        yield 'another run' => [self::USER, 'chat_run:01JD6Q3Z8Y9X7W6V5T4S3R2Q1Q', 'code_run', true];
        yield 'another tool' => [self::USER, 'chat_run:'.self::RUN_ID, 'skill:save_to_folder', true];
        yield 'still open' => [self::USER, 'chat_run:'.self::RUN_ID, 'code_run', false];
    }

    #[DataProvider('approvalsThatDoNotCount')]
    public function testOnlyThisRunsOwnApprovalRunsTheScript(int $owner, string $requestedBy, string $toolName, bool $approved): void
    {
        $approval = new Approval($owner, $requestedBy, $toolName, 'write', time() + 3600);
        $approval->setArgs(['language' => 'python', 'code' => self::SCRIPT, 'input_file_ids' => [], 'timeout_sec' => 60]);
        if ($approved) {
            $approval->markApproved($owner);
        }
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);
        $runner = $this->createMock(CodeRunRunner::class);
        $runner->expects(self::never())->method('executeDirect');

        $result = $this->tool(runner: $runner, approvals: $approvals)->run($this->scope(), $this->state(), ['language' => 'python', 'code' => self::SCRIPT], 91);

        self::assertSame(ChatRunStep::DECLINED, $result->text);
    }

    public function testAnApprovalThatAlreadyRanDoesNotRunTheScriptTwice(): void
    {
        $approval = new Approval(self::USER, 'chat_run:'.self::RUN_ID, 'code_run', 'write', time() + 3600);
        $approval->markApproved(self::USER);
        $approval->markExecuted('chat_run');
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);
        $runner = $this->createMock(CodeRunRunner::class);
        $runner->expects(self::never())->method('executeDirect');

        $result = $this->tool(runner: $runner, approvals: $approvals)->run($this->scope(), $this->state(), ['language' => 'python', 'code' => self::SCRIPT], 91);

        self::assertSame(RegistryChatRunToolbox::ALREADY_RAN, $result->text);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refused(): iterable
    {
        yield 'no script' => [['language' => 'python'], ChatRunCode::NO_CODE];
        yield 'an empty script' => [['language' => 'python', 'code' => " \n"], ChatRunCode::NO_CODE];
        yield 'a script that is not text' => [['language' => 'python', 'code' => ['print(1)']], ChatRunCode::NO_CODE];
        yield 'a script over the limit' => [['language' => 'python', 'code' => str_repeat('ä', (int) (ChatRunCode::MAX_CODE_BYTES / 2) + 1)], ChatRunCode::TOO_LONG];
        yield 'too many files' => [['language' => 'python', 'code' => self::SCRIPT, 'file_ids' => range(1, 11)], ChatRunCode::TOO_MANY_FILES];
        yield 'a file of another chat' => [['language' => 'python', 'code' => self::SCRIPT, 'file_ids' => [99]], sprintf(ChatRunCode::NOT_IN_CHAT, 99)];
        yield 'one of several is foreign' => [['language' => 'python', 'code' => self::SCRIPT, 'file_ids' => [55, 99]], sprintf(ChatRunCode::NOT_IN_CHAT, 99)];
    }

    /** @param array<string, mixed> $args */
    #[DataProvider('refused')]
    public function testABadCallAsksNobodyAndRunsNothing(array $args, string $expected): void
    {
        $runner = $this->createMock(CodeRunRunner::class);
        $runner->expects(self::never())->method('executeDirect');
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->tool(runner: $runner, invoker: $invoker)->run($this->scope(), $this->state(), $args);

        self::assertTrue($result->failed);
        self::assertSame($expected, $result->text);
    }

    public function testARefusalOfThePolicyRunsNothing(): void
    {
        $runner = $this->createMock(CodeRunRunner::class);
        $runner->expects(self::never())->method('executeDirect');
        $invoker = $this->createStub(ToolInvoker::class);
        $invoker->method('invoke')->willReturn(new ToolOutcome(ToolOutcomeKind::Refused, 'Your administrator has switched this off.'));

        $result = $this->tool(runner: $runner, invoker: $invoker)->run($this->scope(), $this->state(), ['language' => 'python', 'code' => self::SCRIPT]);

        self::assertTrue($result->failed);
        self::assertSame('Your administrator has switched this off.', $result->text);
    }

    public function testAFailedScriptGivesTheModelTheEndOfItsErrorsAsData(): void
    {
        $runner = $this->createStub(CodeRunRunner::class);
        $runner->method('executeDirect')->willReturn([
            'outcome' => 'failed', 'status' => 'failed', 'exit_code' => 1, 'stdout' => '',
            'stderr' => str_repeat('x', 3000)."\nNameError: name 'pd' is not defined",
            'artefacts' => [], 'error' => 'The file work did not finish.', 'approval_id' => null, 'compute_run_id' => 'r1',
        ]);
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->method('invoke')->willReturn(new ToolOutcome(ToolOutcomeKind::Done, ''));
        $invoker->expects(self::once())->method('recordRan')->with(self::anything(), self::USER, self::anything(), ToolOutcomeKind::Failed, self::anything(), null);

        $result = $this->tool(runner: $runner, invoker: $invoker)->run($this->scope(), $this->state(), ['language' => 'python', 'code' => self::SCRIPT]);

        self::assertTrue($result->failed);
        self::assertStringStartsWith("The file work did not finish.\n\n".ChatRunCode::ERROR_HEAD."\n…", $result->text);
        self::assertStringContainsString("NameError: name 'pd' is not defined", $result->text);
        self::assertStringEndsWith(ChatRunCode::FAILED_TAIL, $result->text);
        self::assertStringStartsWith("That did not work.\nReason: “The file work did not finish.\n…", (string) $result->shown);
        self::assertStringEndsWith("NameError: name 'pd' is not defined”", (string) $result->shown);
        self::assertLessThan(2400, mb_strlen($result->text));
    }

    public function testAScriptThatNeverStartedIsNotBlamedOnTheScript(): void
    {
        $runner = $this->createStub(CodeRunRunner::class);
        $runner->method('executeDirect')->willReturn([
            'outcome' => 'failed', 'status' => 'failed', 'exit_code' => null, 'stdout' => '', 'stderr' => '',
            'artefacts' => [], 'error' => 'You reached the limit for file work.', 'approval_id' => null, 'compute_run_id' => null,
        ]);

        $result = $this->tool(runner: $runner)->run($this->scope(), $this->state(), ['language' => 'python', 'code' => self::SCRIPT]);

        self::assertTrue($result->failed);
        self::assertSame("You reached the limit for file work.\n\n".ChatRunCode::DID_NOT_RUN, $result->text);
        self::assertSame("That did not work.\nReason: “You reached the limit for file work.”", $result->shown);
    }

    public function testALongOutputIsCut(): void
    {
        $runner = $this->createStub(CodeRunRunner::class);
        $runner->method('executeDirect')->willReturn(self::ok(str_repeat('z', 9000), []));

        $result = $this->tool(runner: $runner)->run($this->scope(), $this->state(), ['language' => 'python', 'code' => self::SCRIPT]);

        self::assertStringEndsWith("\n…\n\n".ChatRunCode::NUMBERS_RULE, $result->text);
        self::assertLessThan(6100 + mb_strlen(ChatRunCode::NUMBERS_RULE), mb_strlen($result->text));
    }

    /**
     * @param list<array{file_id: int, name: string, mime: string, size: int}> $artefacts
     *
     * @return array<string, mixed>
     */
    private static function ok(string $stdout, array $artefacts): array
    {
        return [
            'outcome' => 'ok', 'status' => 'succeeded', 'exit_code' => 0, 'stdout' => $stdout, 'stderr' => '',
            'artefacts' => $artefacts, 'error' => null, 'approval_id' => null, 'compute_run_id' => 'r1',
        ];
    }

    private function tool(?CodeRunRunner $runner = null, ?ToolInvoker $invoker = null, ?ApprovalRepository $approvals = null, ?ChatRunReplyFiles $reply = null, bool $switchedOn = true, int $timeLimit = 60, ?FileGroupDeletionService $drafts = null): ChatRunCode
    {
        $config = $this->createStub(ComputeConfig::class);
        $config->method('isSwitchedOn')->willReturn($switchedOn);
        $config->method('defaultLimits')->willReturn(['timeoutSec' => $timeLimit, 'memoryMb' => 512, 'cpu' => 1.0, 'pids' => 128, 'outputMb' => 50]);
        $chatFiles = $this->createStub(ChatFileRepository::class);
        $chatFiles->method('findInChat')->willReturnCallback(fn (int $userId, int $chatId, ?string $groupKey, int $id): ?File => self::USER === $userId && self::CHAT === $chatId && \in_array($id, [55, 56], true)
            ? $this->file($id, self::USER)
            : null);
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturnCallback(fn (int $id): ?File => match ($id) {
            70, 72, 73 => $this->file($id, self::USER),
            71 => $this->file(71, 8),
            default => null,
        });
        if (null === $invoker) {
            $invoker = $this->createStub(ToolInvoker::class);
            $invoker->method('invoke')->willReturn(new ToolOutcome(ToolOutcomeKind::Done, ''));
        }

        return new ChatRunCode(
            $config,
            $runner ?? $this->createStub(CodeRunRunner::class),
            $chatFiles,
            $files,
            new ChatRunSendGate(
                $this->createStub(ToolRegistry::class),
                $invoker,
                new ChatRunApprovals($approvals ?? $this->createStub(ApprovalRepository::class), new MockClock('2026-12-14 09:00:00'), ApprovalArgsFactory::create()),
            ),
            $reply ?? $this->createStub(ChatRunReplyFiles::class),
            $drafts ?? $this->createStub(FileGroupDeletionService::class),
        );
    }

    private function file(int $id, int $owner): File
    {
        $file = $this->createStub(File::class);
        $file->method('getId')->willReturn($id);
        $file->method('getUserId')->willReturn($owner);
        $file->method('getFileName')->willReturn(match ($id) {
            70, 72 => 'chart.png',
            73 => 'notes.txt',
            default => 'data.csv',
        });

        return $file;
    }

    private function scope(): ChatRunScope
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn(self::CHAT);

        return new ChatRunScope($user, $chat, null);
    }

    private function state(): ChatRunState
    {
        $state = new ChatRunState(self::RUN_ID, self::USER, self::CHAT, null, null, null, 'en', '', [], 1);
        $state->replyMessageId = self::REPLY;

        return $state;
    }
}
