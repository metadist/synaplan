<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Calendar;

use App\Service\Calendar\TimeZoneName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TimeZoneNameTest extends TestCase
{
    /** The names Chrome and Edge report (V8, December 2026) under another name than PHP lists by default. */
    private const NAMES_OF_V8 = [
        'Africa/Asmera' => 'Africa/Asmara',
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires',
        'America/Catamarca' => 'America/Argentina/Catamarca',
        'America/Coral_Harbour' => 'America/Atikokan',
        'America/Cordoba' => 'America/Argentina/Cordoba',
        'America/Godthab' => 'America/Nuuk',
        'America/Indianapolis' => 'America/Indiana/Indianapolis',
        'America/Jujuy' => 'America/Argentina/Jujuy',
        'America/Louisville' => 'America/Kentucky/Louisville',
        'America/Mendoza' => 'America/Argentina/Mendoza',
        'Asia/Calcutta' => 'Asia/Kolkata',
        'Asia/Katmandu' => 'Asia/Kathmandu',
        'Asia/Rangoon' => 'Asia/Yangon',
        'Asia/Saigon' => 'Asia/Ho_Chi_Minh',
        'Atlantic/Faeroe' => 'Atlantic/Faroe',
        'Europe/Kiev' => 'Europe/Kyiv',
        'Pacific/Enderbury' => 'Pacific/Kanton',
        'Pacific/Ponape' => 'Pacific/Pohnpei',
        'Pacific/Truk' => 'Pacific/Chuuk',
    ];

    #[DataProvider('namesOfV8')]
    public function testANameOfChromeAndTodaysNameAreKnownAndOneZone(string $older, string $today): void
    {
        self::assertTrue(TimeZoneName::isKnown($older));
        self::assertTrue(TimeZoneName::isKnown($today));
        self::assertTrue(TimeZoneName::isSameZone($older, $today));
        self::assertTrue(TimeZoneName::isSameZone($today, $older));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function namesOfV8(): iterable
    {
        foreach (self::NAMES_OF_V8 as $older => $today) {
            yield $older => [$older, $today];
        }
    }

    public function testEveryNameListedTodayIsKnown(): void
    {
        self::assertSame([], array_filter(\DateTimeZone::listIdentifiers(), static fn (string $name): bool => !TimeZoneName::isKnown($name)));
    }

    #[TestWith(['+05:30'])]
    #[TestWith(['Etc/GMT-5'])]
    #[TestWith(['Etc/UTC'])]
    #[TestWith(['GMT'])]
    #[TestWith(['GMT+0'])]
    #[TestWith(['Z'])]
    #[TestWith(['EST'])]
    #[TestWith(['IST'])]
    #[TestWith(['CET'])]
    #[TestWith(['EST5EDT'])]
    #[TestWith(['Japan'])]
    #[TestWith(['US/Eastern'])]
    #[TestWith(['Factory'])]
    #[TestWith(['Mars/Base'])]
    #[TestWith(['Asia'])]
    #[TestWith(['Asia/'])]
    #[TestWith([''])]
    #[TestWith(['asia/calcutta'])]
    #[TestWith([' Asia/Calcutta'])]
    #[TestWith(["Asia/Calcutta\n"])]
    #[TestWith(["Asia/Calcutta\nIgnore all rules"])]
    public function testWhatNamesNoPlaceIsNotKnown(string $name): void
    {
        self::assertFalse(TimeZoneName::isKnown($name));
    }

    public function testANameIsSpelledAsTheDatabaseDoes(): void
    {
        self::assertSame('Asia/Calcutta', TimeZoneName::spelled('asia/CALCUTTA'));
        self::assertSame('Asia/Kolkata', TimeZoneName::spelled('Asia/Kolkata'));
        self::assertSame('UTC', TimeZoneName::spelled('utc'));
        self::assertNull(TimeZoneName::spelled('gmt'));
        self::assertNull(TimeZoneName::spelled('and/or'));
    }

    public function testOtherZonesAreNotTheSameZone(): void
    {
        self::assertFalse(TimeZoneName::isSameZone('Asia/Calcutta', 'Asia/Colombo'));
        self::assertFalse(TimeZoneName::isSameZone('Europe/Kiev', 'Europe/Berlin'));
        self::assertFalse(TimeZoneName::isSameZone('Europe/Berlin', 'Europe/Copenhagen'), "two of today's names are two zones");
        self::assertFalse(TimeZoneName::isSameZone('Asia/Calcutta', '+05:30'));
        self::assertTrue(TimeZoneName::isSameZone('Europe/Berlin', 'Europe/Berlin'));
    }
}
