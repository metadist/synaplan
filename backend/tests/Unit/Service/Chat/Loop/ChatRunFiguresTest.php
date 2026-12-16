<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunFigures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChatRunFiguresTest extends TestCase
{
    /** @param list<string> $missing */
    #[DataProvider('cases')]
    public function testTheFiguresTheSeenTextLacks(string $statement, string $seen, array $missing): void
    {
        self::assertSame($missing, ChatRunFigures::missing($statement, $seen));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function cases(): iterable
    {
        yield 'a price the page gives another way' => ['The AEG hob costs £559 [e1].', 'AEG IKE85753FB review. Price: £799.', ['559']];
        yield 'a price with its cents' => ['Precio: **598 €** [e1].', 'Description: 598,00 € · Placa Inducción Balay', []];
        yield 'a price with a dot for its cents' => ['A pagar ahora: 539 € [e1].', 'Rembolso aplic 50€ A pagar ahora 539.00€', []];
        yield 'a width with decimals' => ['Teka IZC 83620, 80 cm [e1].', 'TEKA IZC83620MST, 3 zonas, 80,00 cm, Negro', []];
        yield 'thousands written both ways' => ['It draws 7,400 W [e1].', 'Leistung: 7.400 Watt', []];
        yield 'a decimal the page has' => ['The rate is 2.50% [e1].', 'Deposit facility: 2,5 %', []];
        yield 'a decimal the page lacks' => ['7.4 is the current LTS branch [e1].', 'Symfony 6.4 LTS is in security support.', ['7.4']];
        yield 'one digit is not judged' => ['Oil it every 3–6 months [e1].', 'Alle drei bis sechs Monate nachölen.', []];
        yield 'a year the page lacks' => ['It was released in November 2025 [e1].', 'Latest LTS version: 7.4.26', ['2025']];
        yield 'a date the page has' => ['Fixed on 3 March 2026 [e1].', 'Released 03.03.2026.', []];
        yield 'a date the page lacks' => ['Fixed on 5 March 2026 [e1].', 'Release 4.2 fixed the login on 3 March 2026.', ['2026-03-05']];
        yield 'a date the page writes apart' => ['In effect since 16 September 2026 [e1].', 'Date (with effect from): 2026; Date (with effect from): 16 Sep.', []];
        yield 'a day inside a dotted date' => ['Der Streik läuft seit dem 15. Dezember [e1].', 'Stand: 15.12.2026, 08:00 Uhr', []];
        yield 'a sum the model worked out' => ['That leaves about 489 € [e1].', 'A pagar ahora 539.00€, reembolso 50€', ['489']];
        yield 'the number of a marker is no figure' => ['The sync got faster [e12].', 'The sync got faster.', []];
        yield 'nothing to judge' => ['The fix made every login safer [e1].', 'Release 4.2 fixed the login.', []];
    }

    /**
     * @param array<string, string> $pages
     * @param list<string>|null     $expected
     */
    #[DataProvider('covers')]
    public function testThePagesThatTogetherHoldAStatementsFigures(string $statement, array $pages, ?array $expected): void
    {
        self::assertSame($expected, ChatRunFigures::covering($statement, $pages));
    }

    /** @return iterable<string, array{string, array<string, string>, list<string>|null}> */
    public static function covers(): iterable
    {
        $official = 'https://laravel.example/releases';
        $news = 'https://news.example/laravel';
        $blog = 'https://blog.example/laravel';

        yield 'one page holds them all' => [
            'Laravel 13 was released on 17 March 2026 [e1].',
            [$official => 'Version: 13; Release: Q1 2026', $news => 'Laravel 13, released 17 Mar 2026.', $blog => 'Laravel 13 came out on March 17th, 2026.'],
            [$news],
        ];
        yield 'the page named first wins a tie' => [
            'Laravel 13 needs PHP 8.3 [e1].',
            [$official => 'Version: 13; PHP: 8.3 - 8.5', $news => 'Laravel 13 needs PHP 8.3 to 8.5.'],
            [$official],
        ];
        yield 'two pages together' => [
            'The LTS is 5.2 (patch 5.2.20), supported until April 2029 [e1].',
            [$official => 'Django 5.2.20 (LTS): releases/5.2/django-5.2.20.tar.gz', $news => 'LTS (currently 5.2, supported to April 2029)'],
            [$official, $news],
        ];
        yield 'a figure on no page' => [
            'The AEG hob costs £559 [e1].',
            [$official => 'Price: £799.', $news => 'From £649.'],
            null,
        ];
        yield 'no page at all' => ['It has 12 options [e1].', [], null];
        yield 'nothing to hold' => ['The fix made every login safer [e1].', [$official => 'Anything.'], []];
    }
}
