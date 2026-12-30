<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\File;
use App\Entity\Message;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\TaskFileText;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use PHPUnit\Framework\TestCase;

final class TaskFileTextTest extends TestCase
{
    private const TEXT = 'The contract runs until March.';

    public function testAStepOfATaskGetsTheTextOfTheFileThatStartedIt(): void
    {
        $block = TaskFileText::render(new TaskNode('step_1', Capability::Chat), $this->context(self::TEXT), 'Summarize the contract.');

        self::assertStringContainsString('contract.txt', $block);
        self::assertStringContainsString(self::TEXT, $block);
    }

    public function testATextThatIsInTheInstructionIsNotRepeated(): void
    {
        self::assertSame('', TaskFileText::render(new TaskNode('step_1', Capability::Chat), $this->context(self::TEXT), 'Summarize: '.self::TEXT));
    }

    public function testASummaryOfAnEarlierStepWorksOnThatStepAlone(): void
    {
        $context = $this->context(self::TEXT);

        self::assertSame('', TaskFileText::render(new TaskNode('step_2', Capability::Summarize, ['step_1']), $context, 'The findings.'));
        self::assertStringContainsString(self::TEXT, TaskFileText::render(new TaskNode('step_1', Capability::Summarize), $context, 'Summarize.'));
        self::assertStringContainsString(self::TEXT, TaskFileText::render(new TaskNode('step_2', Capability::Chat, ['step_1']), $context, 'Who signs?'));
    }

    public function testAFileWithoutTextIsSaidAndNotGuessed(): void
    {
        $block = TaskFileText::render(new TaskNode('step_1', Capability::Chat), $this->context(''), 'Summarize the contract.');

        self::assertStringContainsString('No text could be read', $block);
        self::assertStringContainsString('contract.txt', $block);
    }

    public function testALongFileSaysThatItGoesOn(): void
    {
        $block = TaskFileText::render(new TaskNode('step_1', Capability::Chat), $this->context(str_repeat('ä', 50000)), 'Summarize the contract.');

        self::assertLessThan(41000, mb_strlen($block));
        self::assertStringContainsString('The file goes on.', $block);
    }

    public function testAChatTurnIsLeftAsItIs(): void
    {
        self::assertSame('', TaskFileText::render(new TaskNode('n1', Capability::Chat), $this->context(self::TEXT, []), 'Summarize the contract.'));
    }

    /** @param array<string, mixed> $options */
    private function context(string $text, array $options = ['saved_task' => true]): NodeContext
    {
        $message = new Message();
        $message->setText('Summarize the contract.');
        $message->addFile((new File())->setFileName('contract.txt')->setFileText($text));

        return new NodeContext($message, [], 1, [], $options);
    }
}
