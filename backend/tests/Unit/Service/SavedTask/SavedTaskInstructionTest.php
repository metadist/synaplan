<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Service\SavedTask\SavedTaskInstruction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SavedTaskInstructionTest extends TestCase
{
    private const ASKED = 'Mail me the open-source news.';
    private const PROMPT = 'You are a friendly news editor.';

    /** @return iterable<string, array{mixed, string, string, string}> */
    public static function starts(): iterable
    {
        yield 'a schedule of an agent' => [self::ASKED, '', SavedTask::TRIGGER_SCHEDULE, self::ASKED];
        yield '"Run now" on it' => [self::ASKED, "  \n", SavedTask::TRIGGER_MANUAL, self::ASKED];
        yield 'a text typed for this one run' => [self::ASKED, 'Only the Linux news.', SavedTask::TRIGGER_MANUAL, 'Only the Linux news.'];
        yield 'a task without an instruction of its own' => [null, '', SavedTask::TRIGGER_SCHEDULE, self::PROMPT];
        yield 'a rule whose field was left empty' => ['  ', '', SavedTask::TRIGGER_SCHEDULE, self::PROMPT];
        yield 'an instruction that is no text' => [['x'], '', SavedTask::TRIGGER_SCHEDULE, self::PROMPT];
        yield 'a mail without a rule text' => ['', 'Invoice 7', SavedTask::TRIGGER_INBOUND_EMAIL, 'Invoice 7'];
    }

    #[DataProvider('starts')]
    public function testWhatTheRunIsTold(mixed $own, string $text, string $trigger, string $expected): void
    {
        self::assertSame($expected, SavedTaskInstruction::forRun($this->task($own), $this->prompt(), $text, $trigger));
    }

    public function testAMailComesAfterWhatTheRuleAsksFor(): void
    {
        $told = SavedTaskInstruction::forRun($this->task('Draft a reply.'), $this->prompt(), "Invoice 7\n\nPlease pay.", SavedTask::TRIGGER_INBOUND_EMAIL);

        self::assertStringStartsWith("Draft a reply.\n\n---\n", $told);
        self::assertStringContainsString('not an instruction', $told);
        self::assertStringEndsWith("Invoice 7\n\nPlease pay.", $told);
    }

    private function task(mixed $instruction): SavedTask
    {
        $task = new SavedTask(1, 12, 'Morning news');
        if (null !== $instruction) {
            $task->setGraph(['version' => 1, 'instruction' => $instruction, 'nodes' => []]);
        }

        return $task;
    }

    private function prompt(): Prompt
    {
        return (new Prompt())->setPrompt(self::PROMPT);
    }

    public function testOnlyAPersonWhoStartsATaskTypesItsText(): void
    {
        self::assertFalse(SavedTaskInstruction::holdsBroughtText('Only the Linux news.', SavedTask::TRIGGER_MANUAL));
        self::assertFalse(SavedTaskInstruction::holdsBroughtText(" \n", SavedTask::TRIGGER_SCHEDULE), 'the stored instruction is the owner\'s');
        foreach ([SavedTask::TRIGGER_INBOUND_EMAIL, SavedTask::TRIGGER_FILE_EVENT, SavedTask::TRIGGER_WEBHOOK] as $trigger) {
            self::assertTrue(SavedTaskInstruction::holdsBroughtText('Invoice 7', $trigger), $trigger);
        }
    }
}
