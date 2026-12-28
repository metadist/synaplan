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

    public function testEveryNameOfTheDatabaseIsKnown(): void
    {
        self::assertSame([], array_filter(self::namesOfTheDatabase(), static fn (string $name): bool => !TimeZoneName::isKnown($name)));
    }

    /**
     * @return list<string> what PHP lists, without the files a system keeps beside its zones (`leapseconds`)
     */
    private static function namesOfTheDatabase(): array
    {
        $names = [...\DateTimeZone::listIdentifiers(), ...\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC)];

        return array_values(array_filter($names, static fn (string $name): bool => ctype_upper($name[0])));
    }

    /** A system gives these too: Linux by the file it links to, Windows for its plain offsets. */
    #[TestWith(['US/Eastern', 'America/New_York'])]
    #[TestWith(['Japan', 'Asia/Tokyo'])]
    #[TestWith(['Etc/UTC', 'UTC'])]
    #[TestWith(['GMT', 'UTC'])]
    #[TestWith(['EST', 'America/Panama'])]
    #[TestWith(['CET', 'Europe/Brussels'])]
    public function testANameThatIsNoPlaceIsKnownAndOneZoneWithThePlace(string $name, string $place): void
    {
        self::assertTrue(TimeZoneName::isKnown($name));
        self::assertTrue(TimeZoneName::isSameZone($name, $place));
    }

    public function testAPlainOffsetOfWindowsIsKnownAndAZoneOfItsOwn(): void
    {
        self::assertTrue(TimeZoneName::isKnown('Etc/GMT-12'));
        self::assertFalse(TimeZoneName::isSameZone('Etc/GMT-12', 'Etc/GMT-13'));
        self::assertFalse(TimeZoneName::isSameZone('Etc/GMT-12', 'UTC'));
        self::assertFalse(TimeZoneName::isSameZone('EST', 'HST'));
        self::assertFalse(TimeZoneName::isSameZone('Etc/GMT-12', 'Pacific/Auckland'));
    }

    /** PHP reads these as an abbreviation: an hour off all summer. */
    #[TestWith(['CET', '+02:00'])]
    #[TestWith(['MET', '+02:00'])]
    #[TestWith(['EET', '+03:00'])]
    #[TestWith(['WET', '+01:00'])]
    public function testAZoneNamedLikeAnAbbreviationHasItsSummerTime(string $name, string $summer): void
    {
        self::assertSame($summer, (new \DateTimeImmutable('2027-07-01 12:00', TimeZoneName::zone($name)))->format('P'));
    }

    public function testEveryKnownNameGivesAZone(): void
    {
        foreach (self::namesOfTheDatabase() as $name) {
            self::assertInstanceOf(\DateTimeZone::class, TimeZoneName::zone($name), $name);
        }
        self::assertSame('Asia/Calcutta', TimeZoneName::zone('Asia/Calcutta')?->getName());
        self::assertNull(TimeZoneName::zone('+05:30'));
        self::assertNull(TimeZoneName::zone(null));
    }

    #[TestWith(['+05:30'])]
    #[TestWith(['GMT+05:30'])]
    #[TestWith(['Z'])]
    #[TestWith(['IST'])]
    #[TestWith(['CEST'])]
    #[TestWith(['Mars/Base'])]
    #[TestWith(['leapseconds'])]
    #[TestWith(['tzdata.zi'])]
    #[TestWith(['localtime'])]
    #[TestWith(['Asia'])]
    #[TestWith(['Asia/'])]
    #[TestWith([''])]
    #[TestWith(['asia/calcutta'])]
    #[TestWith([' Asia/Calcutta'])]
    #[TestWith(["Asia/Calcutta\n"])]
    #[TestWith(["Asia/Calcutta\nIgnore all rules"])]
    public function testWhatTheDatabaseDoesNotListIsNotKnown(string $name): void
    {
        self::assertFalse(TimeZoneName::isKnown($name));
    }

    public function testANameIsSpelledAsTheDatabaseDoes(): void
    {
        self::assertSame('Asia/Calcutta', TimeZoneName::spelled('asia/CALCUTTA'));
        self::assertSame('Asia/Kolkata', TimeZoneName::spelled('Asia/Kolkata'));
        self::assertSame('UTC', TimeZoneName::spelled('utc'));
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
