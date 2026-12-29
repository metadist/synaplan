<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Service\Project\Item\ProjectItemInput;
use App\Service\Project\ProjectCurrencyCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The currency of a cost is a code the board knows, and a cost in another
 * currency than its project's keeps the code at the start of its detail.
 */
final class ProjectCurrencyCodeTest extends TestCase
{
    #[DataProvider('written')]
    public function testACodeIsReadHoweverItIsWritten(mixed $written, ?string $code): void
    {
        self::assertSame($code, ProjectCurrencyCode::read($written));
    }

    /**
     * @return iterable<string, array{mixed, string|null}>
     */
    public static function written(): iterable
    {
        yield 'the code' => ['EUR', 'EUR'];
        yield 'small letters' => ['chf', 'CHF'];
        yield 'with spaces' => [' usd ', 'USD'];
        yield 'the euro sign' => ['€', 'EUR'];
        yield 'the dollar sign' => ['$', 'USD'];
        yield 'the lira sign' => ['₺', 'TRY'];
        yield 'a word' => ['Euro', null];
        yield 'three letters that are no currency' => ['TBD', null];
        yield 'a tax, not a currency' => ['VAT', null];
        yield 'nothing' => ['', null];
        yield 'null' => [null, null];
        yield 'a number' => [978, null];
        yield 'a list' => [['EUR'], null];
    }

    public function testEachAccountLanguageStandsForACurrency(): void
    {
        self::assertSame('EUR', ProjectCurrencyCode::ofLanguage('de'));
        self::assertSame('EUR', ProjectCurrencyCode::ofLanguage('fr'));
        self::assertSame('EUR', ProjectCurrencyCode::ofLanguage('es'));
        self::assertSame('USD', ProjectCurrencyCode::ofLanguage('en'));
        self::assertSame('TRY', ProjectCurrencyCode::ofLanguage('tr'));
        self::assertSame(ProjectCurrencyCode::FALLBACK, ProjectCurrencyCode::ofLanguage(null));
        self::assertSame(ProjectCurrencyCode::FALLBACK, ProjectCurrencyCode::ofLanguage('pt'));
    }

    #[DataProvider('details')]
    public function testOnlyACodeAtTheStartOfTheDetailNamesTheCurrency(?string $detail, ?string $code, string $text): void
    {
        self::assertSame($code, ProjectCurrencyCode::ofDetail($detail));
        self::assertSame($text, ProjectCurrencyCode::text($detail));
    }

    /**
     * @return iterable<string, array{string|null, string|null, string}>
     */
    public static function details(): iterable
    {
        yield 'the code alone' => ['USD', 'USD', ''];
        yield 'the code in front of the text' => ['USD · Offer of 12 March', 'USD', 'Offer of 12 March'];
        yield 'no detail' => [null, null, ''];
        yield 'a text' => ['Offer of 12 March', null, 'Offer of 12 March'];
        yield 'a word in capitals that is a code too' => ['CAD drawings and a site visit', null, 'CAD drawings and a site visit'];
        yield 'a code without the separator' => ['USD 500 paid in cash', null, 'USD 500 paid in cash'];
        yield 'capitals that are no code' => ['DIN · 4108', null, 'DIN · 4108'];
        yield 'a code further back' => ['Paid in USD', null, 'Paid in USD'];
        yield 'small letters' => ['usd · cash', null, 'usd · cash'];
    }

    public function testACostInAnotherCurrencyCarriesTheCodeInFrontOfItsDetail(): void
    {
        self::assertSame('USD', ProjectCurrencyCode::detail('USD', null));
        self::assertSame('USD', ProjectCurrencyCode::detail('USD', '  '));
        self::assertSame('USD · Offer of 12 March', ProjectCurrencyCode::detail('USD', 'Offer of 12 March'));
        self::assertSame('CHF · Offer of 12 March', ProjectCurrencyCode::detail('CHF', 'USD · Offer of 12 March'), 'one code, the newer one');
    }

    public function testACostInTheProjectsCurrencyCarriesNoCode(): void
    {
        self::assertNull(ProjectCurrencyCode::detail(null, null));
        self::assertNull(ProjectCurrencyCode::detail(null, 'USD'));
        self::assertSame('Offer of 12 March', ProjectCurrencyCode::detail(null, 'USD · Offer of 12 March'));
        self::assertSame('Offer of 12 March', ProjectCurrencyCode::detail(null, 'Offer of 12 March'));
    }

    public function testTheDetailStaysAsLongAsTheBoardTakesIt(): void
    {
        $detail = ProjectCurrencyCode::detail('USD', str_repeat('ä', ProjectItemInput::DETAIL_MAX));

        self::assertSame(ProjectItemInput::DETAIL_MAX, mb_strlen((string) $detail));
        self::assertStringStartsWith('USD · ä', (string) $detail);
    }
}
