<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Service\Mcp\McpToolAnnotations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpToolAnnotationsTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool, bool}>
     */
    public static function hints(): iterable
    {
        yield 'a read' => [['readOnlyHint' => true], false, true];
        yield 'a read that says it is not destructive' => [['readOnlyHint' => true, 'destructiveHint' => false], false, true];
        yield 'no hints' => [[], false, false];
        yield 'a title only' => [['title' => 'Search'], false, false];
        yield 'an additive write' => [['destructiveHint' => false], true, false];
        yield 'an additive write that says so' => [['readOnlyHint' => false, 'destructiveHint' => false], true, false];
        yield 'a destructive write' => [['destructiveHint' => true], true, false];
        yield 'a read that calls itself destructive' => [['readOnlyHint' => true, 'destructiveHint' => true], true, false];
    }

    /**
     * @param array<string, mixed> $annotations
     */
    #[DataProvider('hints')]
    public function testWhatTheHintsSayAToolDoes(array $annotations, bool $changes, bool $onlyReads): void
    {
        self::assertSame($changes, McpToolAnnotations::changesSomething($annotations));
        self::assertSame($onlyReads, McpToolAnnotations::onlyReads($annotations));
    }
}
