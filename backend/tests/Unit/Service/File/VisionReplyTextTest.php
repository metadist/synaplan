<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\VisionReplyText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VisionReplyTextTest extends TestCase
{
    #[DataProvider('replies')]
    public function testCleanKeepsTheAnswerOnly(string $reply, string $expected): void
    {
        self::assertSame($expected, VisionReplyText::clean($reply));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function replies(): iterable
    {
        yield 'plain answer' => [" Eiffel Tower\n", 'Eiffel Tower'];
        yield 'closed block before the answer' => ["<think>\nA tower, iron.\n</think>\n\nEiffel Tower", 'Eiffel Tower'];
        yield 'closed block with attributes' => ['<think type="scratch">iron</think>Eiffel Tower', 'Eiffel Tower'];
        yield 'only a closed block' => ['<think>A tower, iron.</think>', ''];
        yield 'block cut at the token limit' => ["\n<think>\nA tower, iron. It could be", ''];
        yield 'second block cut at the token limit' => ['<think>A tower.</think> <think>Which one', ''];
        yield 'cut inside the opening tag' => ['<think', ''];
        yield 'an open tag that is text of the picture' => ["Prompt format:\n<think>\nyour reasoning", "Prompt format:\n<think>\nyour reasoning"];
        yield 'other tags that start the same' => ['<think-cell> chart, <thinking-cap>', '<think-cell> chart, <thinking-cap>'];
        yield 'test provider prefix after a block' => ['<think>hm</think>Test image description: a dog', 'a dog'];
    }

    #[DataProvider('pictures')]
    public function testAReplyThatOnlySaysThereIsNoTextIsNotText(string $reply, bool $saysNoText): void
    {
        self::assertSame($saysNoText, VisionReplyText::saysNoText($reply));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function pictures(): iterable
    {
        yield 'a sentence' => ['There is no visible text in the image.', true];
        yield 'the words for an empty string' => ['<empty_string>', true];
        yield 'the words in brackets' => ['(empty string)', true];
        yield 'the words with a full stop' => ['An empty string.', true];
        yield 'two quotes' => ['""', true];
        yield 'nothing' => ['', false];
        yield 'a sign that says so' => ['EMPTY', false];
        yield 'a page about strings' => ['An empty string has the length 0.', false];
        yield 'one quote' => ['"', false];
    }
}
