<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Model\AccountLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;

/**
 * A mail text missing in one language is sent in English, and a placeholder
 * that differs is sent to the reader as it stands.
 */
final class EmailTranslationsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function locales(): iterable
    {
        foreach (AccountLanguage::SUPPORTED as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testEveryMailTextExistsWithTheSamePlaceholders(string $locale): void
    {
        $texts = self::texts($locale);

        self::assertSame(array_map(self::placeholders(...), self::texts('en')), array_map(self::placeholders(...), $texts));
        self::assertNotContains('', array_map(trim(...), $texts));
    }

    /** @return array<string, string> dotted key => text, sorted by key */
    private static function texts(string $locale): array
    {
        $texts = (new YamlFileLoader())
            ->load(__DIR__.'/../../translations/emails.'.$locale.'.yaml', $locale, 'emails')
            ->all('emails');
        ksort($texts);

        return $texts;
    }

    /** @return list<string> sorted: a language may put them in another order */
    private static function placeholders(string $text): array
    {
        preg_match_all('/%\w+%/', $text, $found);
        sort($found[0]);

        return $found[0];
    }
}
