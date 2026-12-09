<?php

declare(strict_types=1);

namespace App\Tests\Unit\Plug\Extraction;

use App\Plug\Extraction\ExtractionResult;
use PHPUnit\Framework\TestCase;

final class ExtractionResultTest extends TestCase
{
    public function testAResultWithTextIsItsPair(): void
    {
        $pair = ExtractionResult::of('Plain text', 'tika', ['ext' => 'pdf'], '# Heading')->asPair();

        self::assertSame(['Plain text', ['ext' => 'pdf', 'strategy' => 'tika', 'markdown' => '# Heading']], $pair);
    }

    /**
     * An adapter that returns Markdown only still has a text to keep: a
     * partial read of it must be able to become the chain's fallback.
     */
    public function testMarkdownStandsInForMissingText(): void
    {
        $pair = ExtractionResult::of('', 'docling', ['ext' => 'pdf'], "# Report\n\nFirst page only.")->asPair();

        self::assertSame("# Report\n\nFirst page only.", $pair[0] ?? null);
        self::assertSame("# Report\n\nFirst page only.", $pair[1]['markdown'] ?? null);
        self::assertSame('docling', $pair[1]['strategy'] ?? null);
    }

    public function testAResultWithNeitherHasNoPair(): void
    {
        self::assertNull(ExtractionResult::of('', 'tika')->asPair());
        self::assertNull(ExtractionResult::of('', 'docling', [], "  \n")->asPair());
    }
}
