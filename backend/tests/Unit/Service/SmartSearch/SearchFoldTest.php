<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SmartSearch;

use App\Service\SmartSearch\Index\SearchFold;
use PHPUnit\Framework\TestCase;

final class SearchFoldTest extends TestCase
{
    public function testTurkishCapitalDottedIFoldsToPlainI(): void
    {
        self::assertSame('invoice', SearchFold::fold('İnvoice'));
        self::assertSame('istanbul ili', SearchFold::fold('İSTANBUL İLİ'));
    }

    public function testEveryCodePointStaysOneCodePoint(): void
    {
        $text = 'İzmir İŞ ΟΔΟΣ Straße ÄÖÜ ẞ ſ µ ı';

        self::assertSame(mb_strlen($text), mb_strlen(SearchFold::fold($text)));
    }

    public function testGermanAndEnglishFoldLikeLowercase(): void
    {
        $text = 'Rechnung März Umsätze Straße ÄÖÜ Invoice Quarterly REPORT 2026';

        self::assertSame(mb_strtolower($text), SearchFold::fold($text));
    }

    public function testDotlessIStaysItsOwnLetter(): void
    {
        // MariaDB keeps "ı" apart from "i" too: "kılıç" does not match "kilic".
        self::assertSame('kılıç', SearchFold::fold('Kılıç'));
    }

    public function testFinalSigmaMeetsTheOtherSigma(): void
    {
        self::assertSame(SearchFold::fold('οδοσ'), SearchFold::fold('οδος'));
    }
}
