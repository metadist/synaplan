<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\FileIndexingRow;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FileIndexingRowTest extends TestCase
{
    #[TestWith(['vectorizing', 'vectorizing'])]
    #[TestWith(['vectorized', 'attached'])]
    #[TestWith(['uploaded', 'attached'])]
    public function testAMessageDoesNotEndTheRunThatIndexesItsFile(string $current, string $expected): void
    {
        self::assertSame($expected, FileIndexingRow::statusInMessage($current, 'attached'));
    }
}
