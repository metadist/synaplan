<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunActions;
use App\Service\Chat\Loop\ChatRunCode;
use App\Service\Chat\Loop\ChatRunDocumentEdits;
use App\Service\Chat\Loop\ChatRunDocuments;
use App\Service\Chat\Loop\ChatRunFolders;
use App\Service\Chat\Loop\ChatRunMedia;
use App\Service\Chat\Loop\ChatRunPdfs;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunSends;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatToolResult;
use PHPUnit\Framework\TestCase;

/**
 * A model that changes a file and exports or saves it in one reply names
 * the file as it was. Such a call works on the changed copy and says so;
 * in a later reply the call runs as written and the result names the copy.
 */
final class ChatRunActionsTest extends TestCase
{
    public function testACallOfTheSameReplyWorksOnTheChangedCopyAndSaysSo(): void
    {
        $state = $this->state();
        $state->steps = 4;
        $state->changed = [113 => ['to' => 114, 'step' => 4]];
        $pdfs = $this->createMock(ChatRunPdfs::class);
        $pdfs->expects(self::once())->method('run')->with(self::anything(), $state, ChatRunPdfs::EXPORT, ['file_id' => 114])->willReturn(ChatToolResult::text('Created in this chat:'));

        $result = $this->actions(ChatToolResult::text(''), $pdfs)->run($this->createStub(ChatRunScope::class), $state, ['id' => 'c', 'name' => ChatRunPdfs::EXPORT, 'args' => ['file_id' => '113']]);

        self::assertSame("Created in this chat:\nNote: you changed file_id 113 in this same reply, so this call used the changed copy, file_id 114. For the file as it was, call again in your next reply.", $result->text);
    }

    public function testASaveOfTheSameReplyTakesEachChangedCopyOnce(): void
    {
        $state = $this->state();
        $state->steps = 2;
        $state->changed = [113 => ['to' => 114, 'step' => 2]];
        $sends = $this->createMock(ChatRunSends::class);
        $sends->expects(self::once())->method('run')->with(self::anything(), $state, ChatRunFolders::NAME, ['file_ids' => [114, 120]], null)->willReturn(ChatToolResult::text('Saved.'));

        $result = $this->actions(ChatToolResult::text(''), null, $sends)->run($this->createStub(ChatRunScope::class), $state, ['id' => 'c', 'name' => ChatRunFolders::NAME, 'args' => ['file_ids' => [113, 114, 120]]]);

        self::assertSame(1, substr_count($result->text, 'Note:'));
    }

    public function testInALaterReplyTheCallRunsAsWrittenAndTheResultNamesTheCopy(): void
    {
        $state = $this->state();
        $state->steps = 5;
        $state->changed = [113 => ['to' => 114, 'step' => 3], 114 => ['to' => 116, 'step' => 5]];
        $pdfs = $this->createMock(ChatRunPdfs::class);
        $pdfs->expects(self::once())->method('run')->with(self::anything(), $state, ChatRunPdfs::EXPORT, ['file_id' => 113])->willReturn(ChatToolResult::text('Created in this chat:'));

        $result = $this->actions(ChatToolResult::text(''), $pdfs)->run($this->createStub(ChatRunScope::class), $state, ['id' => 'c', 'name' => ChatRunPdfs::EXPORT, 'args' => ['file_id' => 113]]);

        self::assertStringStartsWith("Created in this chat:\nNote: file_id 113 is the file before your change in this answer; the changed copy is file_id 116.", $result->text);
    }

    public function testARunThatChangedNothingRunsEveryCallAsWritten(): void
    {
        $call = ['id' => 'c', 'name' => ChatRunPdfs::EXPORT, 'args' => ['file_id' => 113]];

        self::assertSame('Done.', $this->actions(ChatToolResult::text('Done.'))->run($this->createStub(ChatRunScope::class), $this->state(), $call)->text);
    }

    public function testAFailedCallStillSaysWhichFileItWorkedOn(): void
    {
        $state = $this->state();
        $state->changed = [113 => ['to' => 114, 'step' => 0]];

        $result = $this->actions(ChatToolResult::failed('No.'))->run($this->createStub(ChatRunScope::class), $state, ['id' => 'c', 'name' => ChatRunPdfs::EXPORT, 'args' => ['file_id' => 113]]);

        self::assertTrue($result->failed);
        self::assertStringContainsString('used the changed copy, file_id 114', $result->text);
    }

    private function actions(ChatToolResult $result, ?ChatRunPdfs $pdfs = null, ?ChatRunSends $sends = null): ChatRunActions
    {
        if (null === $pdfs) {
            $pdfs = $this->createStub(ChatRunPdfs::class);
            $pdfs->method('run')->willReturn($result);
        }
        if (null === $sends) {
            $sends = $this->createStub(ChatRunSends::class);
            $sends->method('run')->willReturn($result);
        }

        return new ChatRunActions($this->createStub(ChatRunDocuments::class), $sends, $this->createStub(ChatRunDocumentEdits::class), $pdfs, $this->createStub(ChatRunMedia::class), $this->createStub(ChatRunCode::class));
    }

    private function state(): ChatRunState
    {
        return new ChatRunState('run', 1, 2, 3, 'anthropic', 'claude-sonnet-5', 'en', '', [], 1);
    }
}
