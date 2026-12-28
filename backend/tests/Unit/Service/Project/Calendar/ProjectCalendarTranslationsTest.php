<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Calendar;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ProjectCalendarTranslationsTest extends TestCase
{
    #[TestWith(['de'])]
    #[TestWith(['es'])]
    #[TestWith(['fr'])]
    #[TestWith(['tr'])]
    public function testEverySentenceExistsWithTheSamePlaceholders(string $locale): void
    {
        $placeholders = static fn (string $text): array => 0 < preg_match_all('/%\w+%/', $text, $found) ? $found[0] : [];

        self::assertSame(array_map($placeholders, self::load('en')), array_map($placeholders, self::load($locale)));
    }

    #[TestWith(['en', '2027-01-14'])]
    #[TestWith(['de', '14.01.2027'])]
    #[TestWith(['fr', '14/01/2027'])]
    public function testTheDayIsWrittenAsTheLanguageDoes(string $locale, string $written): void
    {
        self::assertSame($written, (new \DateTimeImmutable('2027-01-14'))->format(self::load($locale)['day']));
    }

    /** @return array<string, string> */
    private static function load(string $locale): array
    {
        return Yaml::parseFile(__DIR__.'/../../../../../translations/project_calendar.'.$locale.'.yaml')['project_calendar'];
    }
}
