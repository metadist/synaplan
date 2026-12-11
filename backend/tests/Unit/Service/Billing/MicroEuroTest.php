<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Service\Billing\MicroEuro;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Credit is counted in whole millionths of a euro, so what the database
 * returns as decimal text has to come in and go out without losing a digit.
 */
final class MicroEuroTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function decimals(): iterable
    {
        yield 'two places' => ['10.00', 10_000_000];
        yield 'six places' => ['4.500000', 4_500_000];
        yield 'one millionth' => ['0.000001', 1];
        yield 'no places' => ['30', 30_000_000];
        yield 'negative' => ['-0.250000', -250_000];
        yield 'zero' => ['0', 0];
        yield 'a large sum' => ['999999.999999', 999_999_999_999];
        yield 'more than six places are rounded' => ['1.0000005', 1_000_001];
        yield 'text that is no number' => ['', 0];
    }

    #[DataProvider('decimals')]
    public function testDecimalTextIsReadExactly(string $euros, int $micro): void
    {
        self::assertSame($micro, MicroEuro::fromDecimal($euros));
    }

    public function testAnAmountIsWrittenWithSixPlaces(): void
    {
        self::assertSame('10.000000', MicroEuro::toDecimal(10_000_000));
        self::assertSame('0.000001', MicroEuro::toDecimal(1));
        self::assertSame('-0.250000', MicroEuro::toDecimal(-250_000));
        self::assertSame('999999.999999', MicroEuro::toDecimal(999_999_999_999));
        self::assertSame('4.500000', MicroEuro::toDecimal(MicroEuro::fromDecimal('4.5')));
    }

    public function testAFloatIsRoundedToTheNearestMillionth(): void
    {
        self::assertSame(1_818_182, MicroEuro::fromFloat(2.0 / 1.1));
        self::assertSame(-1_818_182, MicroEuro::fromFloat(-2.0 / 1.1));
        self::assertSame(7_500_000, MicroEuro::fromFloat(6.0 * 1.25));
        self::assertSame(5.5, MicroEuro::toFloat(5_500_000));
    }
}
