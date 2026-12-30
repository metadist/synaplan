<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\ReaderOutage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReaderOutageTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function readings(): iterable
    {
        yield 'an empty document' => [['strategy' => 'tika_failed'], false];
        yield 'nothing said' => [[], false];
        yield 'every reader of the chain answered' => [['strategy' => 'chain_exhausted', ReaderOutage::KEY => false], false];
        yield 'one reader of the chain is down' => [['strategy' => 'chain_exhausted', ReaderOutage::KEY => true], true];
        yield 'the reader gave an error' => [['strategy' => 'tika_failed', 'error' => 'Connection refused'], true];
        yield 'the reader cannot read this file' => [['strategy' => 'tika_failed', 'error' => 'HTTP 422', 'refused' => true], false];
        yield 'no page got an answer' => [['strategy' => 'vision_failed'], true];
    }

    /** @param array<string, mixed> $meta */
    #[DataProvider('readings')]
    public function testOnlyAReaderThatDidNotAnswerIsAnOutage(array $meta, bool $outage): void
    {
        self::assertSame($outage, ReaderOutage::in($meta));
    }
}
