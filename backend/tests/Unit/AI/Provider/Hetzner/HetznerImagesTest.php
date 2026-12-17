<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\Hetzner;

use App\AI\Exception\ProviderException;
use App\AI\Provider\Hetzner\HetznerImages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HetznerImagesTest extends TestCase
{
    #[DataProvider('accepted')]
    public function testAnInlineImageOfAReadFormatPasses(string $url): void
    {
        self::assertSame($url, HetznerImages::inlineUrl($url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accepted(): iterable
    {
        yield 'png' => ['data:image/png;base64,iVBORw0KGgo='];
        yield 'jpeg' => ['data:image/jpeg;base64,/9j/4AAQ'];
        yield 'jpg' => ['data:image/jpg;base64,/9j/4AAQ'];
        yield 'gif' => ['data:image/gif;base64,R0lGODlh'];
        yield 'webp upper case' => ['data:IMAGE/WEBP;base64,UklGRg=='];
    }

    public function testALinkIsRefusedWithoutBeingFetched(): void
    {
        try {
            HetznerImages::inlineUrl('http://169.254.169.254/latest/meta-data/');
            self::fail('expected a provider exception');
        } catch (ProviderException $e) {
            self::assertSame(400, $e->getUpstreamStatus());
            self::assertStringContainsString('Upload the image', $e->getMessage());
        }
    }

    #[DataProvider('refusedFormats')]
    public function testAnImageThatCannotBeConvertedIsNamedBeforeTheCall(string $url): void
    {
        try {
            HetznerImages::inlineUrl($url);
            self::fail('expected a provider exception');
        } catch (ProviderException $e) {
            self::assertSame(400, $e->getUpstreamStatus());
            self::assertStringContainsString('PNG, JPEG, GIF or WebP', $e->getMessage());
        }
    }

    public function testAnotherRasterFormatIsConvertedToPng(): void
    {
        if (!extension_loaded('imagick')) {
            self::markTestSkipped('Imagick is not loaded.');
        }
        $bmp = new \Imagick();
        $bmp->newImage(2, 2, new \ImagickPixel('red'));
        $bmp->setImageFormat('bmp');
        $url = 'data:image/bmp;base64,'.base64_encode($bmp->getImageBlob());

        $messages = [['role' => 'user', 'content' => [
            ['type' => 'image_url', 'image_url' => ['url' => $url, 'detail' => 'high']],
        ]]];
        $converted = HetznerImages::inlineOnly($messages)[0]['content'][0]['image_url'];

        self::assertStringStartsWith('data:image/png;base64,', $converted['url']);
        self::assertSame('high', $converted['detail']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedFormats(): iterable
    {
        yield 'heic' => ['data:image/heic;base64,AAAA'];
        yield 'svg' => ['data:image/svg+xml;base64,PHN2Zz4='];
        yield 'no type' => ['data:;base64,AAAA'];
        yield 'no separator' => ['data:image/png'];
    }

    public function testEveryImagePartOfEveryMessageIsChecked(): void
    {
        $messages = [
            ['role' => 'system', 'content' => 'be brief'],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'what is this?'],
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,iVBORw0KGgo=']],
            ]],
        ];
        self::assertSame($messages, HetznerImages::inlineOnly($messages));

        $messages[1]['content'][] = ['type' => 'image_url', 'image_url' => 'https://example.com/cat.png'];
        $this->expectException(ProviderException::class);
        HetznerImages::inlineOnly($messages);
    }
}
