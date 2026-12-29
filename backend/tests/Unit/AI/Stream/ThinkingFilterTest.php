<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Stream;

use App\AI\Stream\ThinkingFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ThinkingFilterTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function texts(): iterable
    {
        yield 'none' => ['Two metres. ', 'Two metres. '];
        yield 'in front' => ["<think>a\nb</think>\n\nTwo metres.", 'Two metres.'];
        yield 'any case' => ['<THINK>a</Think>Two metres.', 'Two metres.'];
        yield 'twice' => ['<think>a</think>Two <think>b</think>metres.', 'Two metres.'];
        yield 'never closed' => ['Two metres.<think>a', 'Two metres.'];
        yield 'a tag that is none' => ['1 <th', '1 <th'];
        yield 'only thinking' => ['<think>a</think>', ''];
    }

    #[DataProvider('texts')]
    public function testItIsTheSameInOnePieceAndByteByByte(string $text, string $visible): void
    {
        self::assertSame($visible, ThinkingFilter::strip($text));

        $filter = new ThinkingFilter();
        $out = '';
        foreach (str_split($text) as $byte) {
            $out .= $filter->feed($byte);
        }
        self::assertSame($visible, $out.$filter->rest());
    }
}
