<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\Service\Media\StoredMediaName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoredMediaNameTest extends TestCase
{
    public function testTheNameKeepsItsReadablePartsAndEndsInARandomSuffix(): void
    {
        $name = StoredMediaName::build(7, 'OpenAI', 'png');

        self::assertMatchesRegularExpression('/^media_7_openai_\d{10}_[0-9a-f]{8}\.png$/', $name);
        self::assertTrue(StoredMediaName::matches($name));
    }

    public function testNamesBuiltInTheSameSecondDiffer(): void
    {
        $names = [];
        for ($i = 0; $i < 50; ++$i) {
            $names[] = StoredMediaName::build(1, 'openai', 'png');
        }

        self::assertCount(50, array_unique($names));
    }

    public function testAProviderNameWithOtherCharactersIsReducedToLettersAndDigits(): void
    {
        self::assertMatchesRegularExpression('/^media_1_gptimage1_\d{10}_[0-9a-f]{8}\.mp4$/', StoredMediaName::build(1, 'gpt-image/1', 'mp4'));
        self::assertMatchesRegularExpression('/^media_1_unknown_\d{10}_[0-9a-f]{8}\.png$/', StoredMediaName::build(1, '../', 'png'));
    }

    public function testAnExtensionThatIsNotLettersAndDigitsCannotLeaveTheFolder(): void
    {
        self::assertMatchesRegularExpression('/^media_1_openai_\d{10}_[0-9a-f]{8}\.png$/', StoredMediaName::build(1, 'openai', '.PNG'));

        foreach (['', 'png/../../x', "png\0", 'p g'] as $extension) {
            $name = StoredMediaName::build(1, 'openai', $extension);

            self::assertMatchesRegularExpression('/^media_1_openai_\d{10}_[0-9a-f]{8}\.bin$/', $name);
            self::assertTrue(StoredMediaName::matches($name));
        }
    }

    #[DataProvider('names')]
    public function testMatchesOnlyStoredMediaNames(string $name, bool $expected): void
    {
        self::assertSame($expected, StoredMediaName::matches($name));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function names(): iterable
    {
        yield 'with suffix' => ['media_1_openai_1797574731_0a1b2c3d.png', true];
        yield 'earlier release, no suffix' => ['media_1_openai_1797574731.png', true];
        yield 'video' => ['media_12_google_1797342667_ffffffff.mp4', true];
        yield 'suffix too short' => ['media_1_openai_1797574731_0a1b.png', false];
        yield 'suffix not hex' => ['media_1_openai_1797574731_zzzzzzzz.png', false];
        yield 'uploaded file' => ['media_1_google_cat.png', false];
        yield 'in a folder' => ['2026/12/media_1_openai_1797574731_0a1b2c3d.png', false];
        yield 'other name' => ['Offer.docx', false];
    }
}
