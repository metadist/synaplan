<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\ImageFrame;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageFrameTest extends TestCase
{
    public function testARequestWithoutSizeOrRatioNamesNoFrame(): void
    {
        self::assertNull(ImageFrame::fromRequest(null, null));
    }

    public function testASizeIsKeptAndCarriesItsRatioInLowestTerms(): void
    {
        $frame = ImageFrame::fromRequest('1024x1536', null);

        self::assertNotNull($frame);
        self::assertFalse($frame->auto);
        self::assertSame('1024x1536', $frame->size());
        self::assertSame('2:3', $frame->aspectRatio());
        self::assertSame(['size' => '1024x1536', 'aspect_ratio' => '2:3'], $frame->options());
    }

    public function testAutoLeavesTheShapeToTheModel(): void
    {
        $frame = ImageFrame::fromRequest('auto', null);

        self::assertNotNull($frame);
        self::assertTrue($frame->auto);
        self::assertSame('auto', $frame->size());
        self::assertSame(['size' => 'auto'], $frame->options());
    }

    #[DataProvider('ratios')]
    public function testARatioGetsAPixelSizeOfItsShape(string $ratio, string $size, string $reduced): void
    {
        $frame = ImageFrame::fromRequest(null, $ratio);

        self::assertNotNull($frame);
        self::assertSame($size, $frame->size());
        self::assertSame($reduced, $frame->aspectRatio());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function ratios(): iterable
    {
        yield 'square' => ['1:1', '1024x1024', '1:1'];
        yield 'portrait price size' => ['2:3', '1024x1536', '2:3'];
        yield 'landscape price size' => ['3:2', '1536x1024', '3:2'];
        yield 'not in lowest terms' => ['4:6', '1024x1536', '2:3'];
        yield 'about one megapixel' => ['3:4', '880x1184', '3:4'];
        yield 'phone' => ['9:16', '768x1360', '9:16'];
        yield 'widest' => ['8:1', '2896x368', '8:1'];
    }

    public function testSizeAndRatioTogetherAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('either "size" or "aspect_ratio"');

        ImageFrame::fromRequest('1024x1024', '1:1');
    }

    #[DataProvider('badSizes')]
    public function testAMalformedSizeIsRefused(mixed $size): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('size must be');

        ImageFrame::fromRequest($size, null);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badSizes(): iterable
    {
        yield 'word' => ['huge'];
        yield 'empty' => [''];
        yield 'number' => [1024];
        yield 'list' => [['1024x1024']];
        yield 'true' => [true];
        yield 'upper case auto' => ['AUTO'];
        yield 'side too small' => ['100x1024'];
        yield 'side too large' => ['4097x1024'];
        yield 'five digits' => ['10240x1024'];
        yield 'too narrow a shape' => ['256x4096'];
        yield 'zero side' => ['000x1024'];
        yield 'negative' => ['-1024x1024'];
        yield 'decimal' => ['1024.5x1024'];
        yield 'upper case x' => ['1024X1024'];
        yield 'spaces' => ['1024 x 1024'];
        yield 'trailing newline' => ["1024x1024\n"];
        yield 'extra text' => ['1024x1024; drop'];
        yield 'ratio in size' => ['3:4'];
    }

    #[DataProvider('badRatios')]
    public function testAMalformedRatioIsRefused(mixed $ratio): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('aspect_ratio must be');

        ImageFrame::fromRequest(null, $ratio);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badRatios(): iterable
    {
        yield 'word' => ['portrait'];
        yield 'empty' => [''];
        yield 'number' => [1.5];
        yield 'list' => [['3:4']];
        yield 'zero term' => ['0:4'];
        yield 'leading zero' => ['03:4'];
        yield 'three digits' => ['100:99'];
        yield 'decimal' => ['19.5:9'];
        yield 'too wide' => ['9:1'];
        yield 'too narrow' => ['1:9'];
        yield 'size in ratio' => ['1024x1536'];
        yield 'auto' => ['auto'];
        yield 'trailing newline' => ["3:4\n"];
        yield 'three terms' => ['3:4:5'];
    }

    public function testPreferringTakesTheSizeBeforeTheRatioAndNeverThrows(): void
    {
        self::assertSame('1536x1024', ImageFrame::preferring('1536x1024', '9:16')?->size());
        self::assertSame('9:16', ImageFrame::preferring(null, '9:16')?->aspectRatio());
        self::assertSame('9:16', ImageFrame::preferring('huge', '9:16')?->aspectRatio());
        self::assertNull(ImageFrame::preferring('huge', 'tall'));
        self::assertNull(ImageFrame::preferring(null, null));
        self::assertNull(ImageFrame::preferring(['x'], 7));
    }

    public function testProviderOptionsAreReadBackAsTheSameFrame(): void
    {
        $odd = ImageFrame::ofSize('2528x3264');
        self::assertSame('79:102', $odd->aspectRatio());

        $back = ImageFrame::fromOptions($odd->options());
        self::assertNotNull($back);
        self::assertSame('2528x3264', $back->size());

        $auto = ImageFrame::fromOptions(ImageFrame::ofSize('auto')->options());
        self::assertTrue($auto?->auto);
    }

    public function testOptionsWithoutARatioCarryNoFrame(): void
    {
        // The default size every caller sends is not a request for a shape.
        self::assertNull(ImageFrame::fromOptions(['size' => '1024x1024']));
        self::assertNull(ImageFrame::fromOptions([]));
        self::assertNull(ImageFrame::fromOptions(['aspect_ratio' => '']));
        self::assertNull(ImageFrame::fromOptions(['aspect_ratio' => 'wide']));
        self::assertNull(ImageFrame::fromOptions(['aspect_ratio' => '20:1']));
        self::assertNull(ImageFrame::fromOptions(['aspect_ratio' => ['3:4']]));
    }

    public function testARatioWithoutAUsableSizeStillMakesAFrame(): void
    {
        $frame = ImageFrame::fromOptions(['size' => 'big', 'aspect_ratio' => '3:4']);

        self::assertSame('880x1184', $frame?->size());
    }

    #[DataProvider('nearestRatios')]
    public function testTheNearestRatioOfAListIsChosen(string $size, string $expected): void
    {
        $allowed = ['1:1', '2:3', '3:2', '3:4', '4:3', '9:16', '16:9', '19.5:9'];

        self::assertSame($expected, ImageFrame::ofSize($size)->nearestRatio($allowed));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nearestRatios(): iterable
    {
        yield 'exact' => ['1024x1536', '2:3'];
        yield 'letter page' => ['2528x3264', '3:4'];
        yield 'almost square' => ['1024x1040', '1:1'];
        yield 'full hd' => ['1920x1080', '16:9'];
        yield 'decimal term' => ['2600x1200', '19.5:9'];
        yield 'beyond the list' => ['4096x512', '19.5:9'];
    }

    public function testAutoAndABrokenListFallBackToTheFirstRatio(): void
    {
        self::assertSame('1:1', ImageFrame::ofSize('auto')->nearestRatio(['1:1', '3:4']));
        self::assertSame('x', ImageFrame::ofSize('1024x1536')->nearestRatio(['x', '0:3', '3:0']));
    }

    #[DataProvider('nearestSizes')]
    public function testTheNearestSizeOfAListIsChosen(string $size, string $expected): void
    {
        $allowed = ['1024x1024', '1344x768', '1280x960', '960x1280', '768x1344', '2048x2048'];

        self::assertSame($expected, ImageFrame::ofSize($size)->nearestSize($allowed));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nearestSizes(): iterable
    {
        yield 'portrait' => ['1024x1536', '960x1280'];
        yield 'phone' => ['1080x1920', '768x1344'];
        yield 'landscape' => ['1536x1024', '1280x960'];
        yield 'small square' => ['512x512', '1024x1024'];
        yield 'large square takes the closer pixel count' => ['1920x1920', '2048x2048'];
    }

    public function testAutoFallsBackToTheFirstSize(): void
    {
        self::assertSame('1024x1024', ImageFrame::ofSize('auto')->nearestSize(['1024x1024', '960x1280']));
    }

    #[DataProvider('fittedSizes')]
    public function testASizeIsFittedIntoFreeSizeRules(string $size, string $expected): void
    {
        self::assertSame($expected, ImageFrame::ofSize($size)->fitted(16, 3840, 3.0, 655_360, 8_294_400));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fittedSizes(): iterable
    {
        yield 'already valid' => ['1536x864', '1536x864'];
        yield 'standard' => ['1024x1536', '1024x1536'];
        yield 'rounded to sixteen' => ['1000x1500', '1008x1504'];
        yield 'too few pixels' => ['512x512', '816x816'];
        yield 'too many pixels' => ['2560x3312', '2528x3280'];
        yield 'edge too long' => ['4096x1400', '3840x1312'];
        yield 'too wide a shape' => ['4096x512', '2512x848'];
        yield 'too narrow a shape' => ['512x4096', '848x2512'];
    }

    public function testEveryFittedSizeObeysTheRules(): void
    {
        foreach (range(256, 4096, 97) as $width) {
            foreach (range(256, 4096, 89) as $height) {
                try {
                    $frame = ImageFrame::ofSize($width.'x'.$height);
                } catch (\InvalidArgumentException) {
                    continue;
                }
                [$w, $h] = array_map('intval', explode('x', $frame->fitted(16, 3840, 3.0, 655_360, 8_294_400)));
                $label = $width.'x'.$height.' => '.$w.'x'.$h;

                self::assertSame(0, $w % 16, $label);
                self::assertSame(0, $h % 16, $label);
                self::assertLessThanOrEqual(3840, max($w, $h), $label);
                self::assertGreaterThanOrEqual(655_360, $w * $h, $label);
                self::assertLessThanOrEqual(8_294_400, $w * $h, $label);
                self::assertLessThanOrEqual(3.0, max($w, $h) / min($w, $h), $label);
            }
        }
    }

    public function testAutoStaysAutoWhenFitted(): void
    {
        self::assertSame('auto', ImageFrame::ofSize('auto')->fitted(16, 3840, 3.0, 655_360, 8_294_400));
    }
}
