<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Stream;

use App\AI\Stream\AnswerWithoutThinking;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnswerWithoutThinkingTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function texts(): iterable
    {
        yield 'none' => ['Two metres. ', 'Two metres. '];
        yield 'in front' => ["<think>a\nb</think>\n\nTwo metres.", 'Two metres.'];
        yield 'any case' => ['<THINK>a</Think>Two metres.', 'Two metres.'];
        yield 'a tag with an attribute' => ['<think type="x">a</think >Two metres.', 'Two metres.'];
        yield 'another tag' => ['<thinking>a', '<thinking>a'];
        yield 'only thinking' => ['<think>a</think>', ''];
        yield 'never closed' => ['Two metres.<think>secret', 'Two metres.'];
        yield 'between two pieces' => ['Two <think>b</think>metres.', 'Two metres.'];
        yield 'between two paragraphs' => ["One.<think>b</think>\n\nTwo.", "One.\n\nTwo."];
        yield 'a table on the same line' => ["<think>a</think>| A | B |\n|---|---|", "| A | B |\n|---|---|"];
        yield 'an answer stored as JSON' => ['{"BTEXT":"<think>secret<\/think>Two metres."}', '{"BTEXT":"Two metres."}'];

        yield 'a block in a block' => ['<think>a<think>b</think>secret</think>Two metres.', 'Two metres.'];
        yield 'a block in a later block' => ['<think>a</think>One. <think>b<think>c</think>secret</think>Two.', 'One. Two.'];
        yield 'no opening tag' => ['secret</think>Two metres.', 'Two metres.'];
        yield 'thinking about the closing tag' => ['<think>What </think> means. secret</think>It ends.', 'It ends.'];
        yield 'thinking about the opening tag' => ['<think>What <think> means.</think>It begins.', 'It begins.'];
        yield 'thinking with an open code block' => ["<think>```\nsecret\n</think>Run:\n```\nls\n```", "Run:\n```\nls\n```"];

        yield 'tags in inline code' => ['<think>a</think>Use `<think>` and ``</think>``.', 'Use `<think>` and ``</think>``.'];
        yield 'tags in a code block' => ["<think>a</think>```xml\n<think>x</think>\n```\nEnd", "```xml\n<think>x</think>\n```\nEnd"];
        yield 'a tag in an indented block' => ["1. a\n   ~~~\n   </think>\n   ~~~\nEnd", "1. a\n   ~~~\n   </think>\n   ~~~\nEnd"];
        yield 'an open code block hides nothing' => ["```py\nrun()\n<think>secret</think>end", "```py\nrun()\nend"];
        yield 'nor does an open backtick' => ["`a <think>secret</think>b\nc `", "`a b\nc `"];
    }

    #[DataProvider('texts')]
    public function testOnlyTheAnswerIsLeft(string $stored, string $answer): void
    {
        self::assertSame($answer, AnswerWithoutThinking::of($stored));
    }
}
