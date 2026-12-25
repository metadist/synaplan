<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Model\AccountLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * A missing key falls back to English without an error, so a person would
 * read a refusal in the wrong language and no other test would notice.
 */
final class ApprovalsCatalogTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (AccountLanguage::SUPPORTED as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testEveryTextExistsWithTheSamePlaceholders(string $locale): void
    {
        $english = self::texts('en');
        $translated = self::texts($locale);

        self::assertSame(array_keys($english), array_keys($translated));
        foreach ($english as $key => $text) {
            self::assertNotSame('', trim($translated[$key]), $key);
            self::assertSame(self::placeholders($text), self::placeholders($translated[$key]), $key);
        }
    }

    /**
     * @return array<string, string> dotted key => text, sorted by key
     */
    private static function texts(string $locale): array
    {
        $catalog = Yaml::parseFile(dirname(__DIR__, 4).'/translations/approvals.'.$locale.'.yaml');
        $texts = self::flatten($catalog['approval'], '');
        ksort($texts);

        return $texts;
    }

    /**
     * @param array<array-key, mixed> $entries
     *
     * @return array<string, string>
     */
    private static function flatten(array $entries, string $prefix): array
    {
        $texts = [];
        foreach ($entries as $key => $entry) {
            if (is_array($entry)) {
                $texts += self::flatten($entry, $prefix.$key.'.');
            } else {
                $texts[$prefix.$key] = (string) $entry;
            }
        }

        return $texts;
    }

    /**
     * @return list<string>
     */
    private static function placeholders(string $text): array
    {
        preg_match_all('/%\w+%/', $text, $matches);
        $names = $matches[0];
        sort($names);

        return $names;
    }
}
