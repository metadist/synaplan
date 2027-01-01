<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document\Model;

use App\Service\Document\Model\SheetDate;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SheetDateTest extends TestCase
{
    #[TestWith(['2027-01-31', 'dd.mm.yyyy', 46418.0])]
    #[TestWith(['2027-01-31 12:00', 'yyyy-mm-dd', 46418.5])]
    #[TestWith(['2027-01-31T06:00:00', 'm/d/yy h:mm', 46418.25])]
    #[TestWith([' 2024-02-29 ', '[$-de-DE]d. mmmm yyyy', 45351.0])]
    #[TestWith(['2027-02-30', 'dd.mm.yyyy', null])]
    #[TestWith(['31.01.2027', 'dd.mm.yyyy', null])]
    #[TestWith(['2027-01-31', 'General', null])]
    #[TestWith(['2027-01-31', '@', null])]
    #[TestWith(['2027-01-31', '#,##0.00 "day"', null])]
    #[TestWith(['2027-01-31', null, null])]
    public function testADayWrittenAsTextIsTheNumberOfTheFile(string $text, ?string $format, ?float $number): void
    {
        self::assertSame($number, SheetDate::number($text, $format));
    }

    #[TestWith([46418, 'dd.mm.yyyy', '2027-01-31'])]
    #[TestWith([46418.5, 'yyyy-mm-dd', '2027-01-31 12:00'])]
    #[TestWith([46418.999999, 'yyyy-mm-dd', '2027-02-01'])]
    #[TestWith([0.5, 'h:mm', null])]
    #[TestWith([1.5, '[h]:mm', null])]
    #[TestWith([46418, '0.00', null])]
    #[TestWith([-3, 'dd.mm.yyyy', null])]
    #[TestWith(['46418', 'dd.mm.yyyy', null])]
    public function testADayIsShownAsText(int|float|string $number, string $format, ?string $text): void
    {
        self::assertSame($text, SheetDate::text($number, $format));
    }
}
