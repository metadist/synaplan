<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\Service\Media\MediaUsageFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaUsageFieldsTest extends TestCase
{
    /**
     * @param list<mixed>          $videos
     * @param array<string, mixed> $expected
     */
    #[DataProvider('videos')]
    public function testAVideoCarriesWhatItsProviderCharged(array $videos, array $expected): void
    {
        self::assertSame(['duration_seconds' => 5.0, 'resolution' => '720p'] + $expected, MediaUsageFields::of('video', 5.0, '720p', null, null, $videos));
    }

    /**
     * @return iterable<string, array{list<mixed>, array<string, mixed>}>
     */
    public static function videos(): iterable
    {
        yield 'an amount' => [[['url' => 'https://example.com/a.mp4', 'provider_cost' => 0.39]], ['provider_cost' => 0.39]];
        yield 'a whole number' => [[['provider_cost' => 1]], ['provider_cost' => 1.0]];
        yield 'nothing charged' => [[['provider_cost' => 0]], ['provider_cost' => 0.0]];
        yield 'only the first video counts' => [[['url' => 'https://example.com/a.mp4'], ['provider_cost' => 0.39]], []];
        yield 'no amount' => [[['url' => 'https://example.com/a.mp4']], []];
        yield 'an amount that is not a number' => [[['provider_cost' => '0.39']], []];
        yield 'an unknown amount' => [[['provider_cost' => null]], []];
        yield 'a video that is only its address' => [['https://example.com/a.mp4'], []];
        yield 'no video' => [[], []];
    }

    public function testAnImageIsNotBilledByAVideoAmount(): void
    {
        self::assertSame(
            ['images' => 1.0, 'quality' => 'high', 'size' => '1024x1024'],
            MediaUsageFields::of('image', 8.0, null, 'high', '1024x1024', [['url' => 'https://example.com/a.png', 'provider_cost' => 0.39]]),
        );
    }
}
