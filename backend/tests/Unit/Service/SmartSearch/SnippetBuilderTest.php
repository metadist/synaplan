<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SmartSearch;

use App\Service\SmartSearch\Index\FulltextQuery;
use App\Service\SmartSearch\SnippetBuilder;
use PHPUnit\Framework\TestCase;

final class SnippetBuilderTest extends TestCase
{
    public function testCentersOnTheFirstMatch(): void
    {
        $body = str_repeat('filler ', 60).'the invoice total is due in March '.str_repeat('tail ', 60);

        $snippet = SnippetBuilder::build($body, ['invoice']);

        self::assertNotNull($snippet);
        self::assertStringStartsWith('…', $snippet);
        self::assertStringEndsWith('…', $snippet);
        self::assertStringContainsString('invoice total', $snippet);
    }

    public function testCapitalDottedIBeforeTheMatchDoesNotShiftTheExcerpt(): void
    {
        // 180 capital dotted Is, then the match at character 200.
        $body = str_repeat('İİİİİİİİİ ', 20).'invoice total is due in March '.str_repeat('tail ', 60);

        $snippet = SnippetBuilder::build($body, ['invoice']);

        self::assertNotNull($snippet);
        // "…" plus the 40 lead characters, then the matched word.
        self::assertSame(41, mb_strpos($snippet, 'invoice total'));
    }

    public function testFoldedTermsFindTheWordWrittenEitherWay(): void
    {
        $filler = str_repeat('filler ', 60);

        $dotted = SnippetBuilder::build($filler.'İnvoice total is due '.$filler, (new FulltextQuery('invoice'))->terms);
        $plain = SnippetBuilder::build($filler.'invoice total is due '.$filler, (new FulltextQuery('İnvoice'))->terms);

        self::assertSame(41, mb_strpos((string) $dotted, 'İnvoice total'));
        self::assertSame(41, mb_strpos((string) $plain, 'invoice total'));
    }

    public function testGermanMatchIsUnchanged(): void
    {
        $body = str_repeat('Überweisung für Straße ', 10).'die Umsätze im März '.str_repeat('Ende ', 60);

        $snippet = SnippetBuilder::build($body, (new FulltextQuery('Umsätze'))->terms);

        self::assertSame(41, mb_strpos((string) $snippet, 'Umsätze im März'));
    }

    public function testShortBodyIsReturnedWhole(): void
    {
        self::assertSame('Quarterly plan', SnippetBuilder::build("  Quarterly\n plan ", ['plan']));
    }

    public function testNoMatchStartsAtTheBeginning(): void
    {
        $snippet = SnippetBuilder::build(str_repeat('word ', 80), ['missing']);

        self::assertNotNull($snippet);
        self::assertStringStartsWith('word', $snippet);
    }

    public function testEmptyBodyHasNoSnippet(): void
    {
        self::assertNull(SnippetBuilder::build('   ', ['x']));
    }
}
