<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\FileNamePattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileNamePatternTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function exactCases(): iterable
    {
        yield 'empty pattern takes every name' => ['', 'offer.pdf', true];
        yield 'star takes every name' => ['*', 'offer.pdf', true];
        yield 'exact name' => ['offer.pdf', 'offer.pdf', true];
        yield 'case does not count' => ['Offer.PDF', 'offer.pdf', true];
        yield 'star in the middle' => ['offer-*.pdf', 'offer-2026.pdf', true];
        yield 'extension glob' => ['*.pdf', 'offer.docx', false];
        yield 'a space is not a hyphen' => ['offer 2026.pdf', 'offer-2026.pdf', false];
        yield 'regex characters stay literal' => ['offer (1).pdf', 'offer (1).pdf', true];
        yield 'regex characters do not widen' => ['offer.pdf', 'offerxpdf', false];
        yield 'a name that is not UTF-8 still matches' => ['*.pdf', "Bericht\xE4.pdf", true];
    }

    #[DataProvider('exactCases')]
    public function testMatches(string $pattern, string $name, bool $expected): void
    {
        self::assertSame($expected, FileNamePattern::matches($pattern, $name));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function looseCases(): iterable
    {
        // Seen live: the planner wrote a space where the file has a hyphen.
        yield 'space for a hyphen' => ['qa-live 20261218-084941-manual-again-bericht.pdf', 'qa-live-20261218-084941-manual-again-bericht.pdf', true];
        yield 'underscore for a space' => ['Angebot_2026 final.pdf', 'Angebot 2026-final.pdf', true];
        yield 'run of separators for one' => ['Angebot - 2026.pdf', 'Angebot_2026.pdf', true];
        yield 'no-break space for a hyphen' => ["Projekt\u{202F}2026.pdf", 'Projekt-2026.pdf', true];
        yield 'star still works' => ['offer *.pdf', 'offer-2026.pdf', true];
        yield 'a separator is not nothing' => ['offer 2026.pdf', 'offer2026.pdf', false];
        yield 'a dot is not a separator' => ['offer 2026.pdf', 'offer.2026.pdf', false];
        yield 'other name' => ['offer.pdf', 'invoice.pdf', false];
        yield 'a name that is not UTF-8 matches only as written' => ['Bericht 2026*.pdf', "Bericht-2026\xE4.pdf", false];
        yield 'a name that is not UTF-8 matches exactly' => ['Bericht-2026*.pdf', "Bericht-2026\xE4.pdf", true];
    }

    #[DataProvider('looseCases')]
    public function testMatchesLoosely(string $pattern, string $name, bool $expected): void
    {
        self::assertSame($expected, FileNamePattern::matchesLoosely($pattern, $name));
    }

    public function testTheNameAsWrittenWinsOverItsLookalikes(): void
    {
        $rows = [['name' => 'Vertrag_final.pdf'], ['name' => 'Vertrag-final.pdf'], ['name' => 'Vertrag final.pdf']];

        self::assertSame([['name' => 'Vertrag-final.pdf']], FileNamePattern::pick('Vertrag-final.pdf', $rows));
        self::assertSame([['name' => 'Vertrag final.pdf']], FileNamePattern::pick('vertrag final.pdf', $rows));
    }

    public function testALookalikeIsTakenOnlyWhenNothingFitsAsWritten(): void
    {
        $rows = [['name' => 'qa-live-1-bericht.pdf'], ['name' => 'qa-live-2-bericht.pdf']];

        self::assertSame([['name' => 'qa-live-1-bericht.pdf']], FileNamePattern::pick('qa live 1-bericht.pdf', $rows));
        self::assertSame([], FileNamePattern::pick('qa live 3-bericht.pdf', $rows));
        self::assertSame($rows, FileNamePattern::pick('', $rows));
    }
}
