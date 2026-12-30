<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\FileFailure;
use App\Service\File\TextTooLarge;
use PHPUnit\Framework\TestCase;

final class TextTooLargeTest extends TestCase
{
    private string $limit;

    protected function setUp(): void
    {
        $this->limit = (string) ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->limit);
    }

    public function testATextThatFitsIsRead(): void
    {
        self::assertStringContainsString('final class', TextTooLarge::read(__FILE__));
    }

    public function testATextThatWouldEndTheProcessIsRefusedBeforeItIsRead(): void
    {
        ini_set('memory_limit', (string) (memory_get_usage(true) + 64 * 1024 * 1024));

        try {
            TextTooLarge::check(60 * 1024 * 1024);
            self::fail('60 MB do not fit three times into 64 MB');
        } catch (TextTooLarge $e) {
            self::assertSame(FileFailure::TOO_MUCH_TEXT, FileFailure::ofError($e));
        }
        TextTooLarge::check(1024 * 1024);
    }

    public function testWithoutALimitNothingIsRefused(): void
    {
        ini_set('memory_limit', '-1');

        TextTooLarge::check(\PHP_INT_MAX >> 4);
        $this->addToAssertionCount(1);
    }
}
