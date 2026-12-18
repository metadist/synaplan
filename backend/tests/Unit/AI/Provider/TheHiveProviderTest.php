<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Credential\ProviderKeyStore;
use App\AI\Provider\TheHiveProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TheHiveProviderTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, array{width: int, height: int}}>
     */
    public static function imageSizes(): iterable
    {
        yield 'nothing asked' => [[], ['width' => 1024, 'height' => 1024]];
        yield 'a default size without a ratio is kept' => [['size' => '1024x1024'], ['width' => 1024, 'height' => 1024]];
        yield 'auto is the model default' => [['size' => 'auto'], ['width' => 1024, 'height' => 1024]];
        yield 'portrait' => [['size' => '1024x1536', 'aspect_ratio' => '2:3'], ['width' => 960, 'height' => 1280]];
        yield 'letter page' => [['size' => '2528x3264', 'aspect_ratio' => '79:102'], ['width' => 960, 'height' => 1280]];
        yield 'phone' => [['size' => '768x1360', 'aspect_ratio' => '9:16'], ['width' => 768, 'height' => 1344]];
        yield 'landscape' => [['size' => '1536x1024', 'aspect_ratio' => '3:2'], ['width' => 1280, 'height' => 960]];
        yield 'wide' => [['size' => '1360x768', 'aspect_ratio' => '16:9'], ['width' => 1344, 'height' => 768]];
        yield 'the emoji model has one size' => [['model' => 'emoji', 'size' => '1024x1536', 'aspect_ratio' => '2:3'], ['width' => 512, 'height' => 512]];
    }

    /**
     * TheHive renders five sizes; a requested shape goes to the nearest one
     * instead of reaching the API as it came.
     *
     * @param array<string, mixed>           $options
     * @param array{width: int, height: int} $expected
     */
    #[DataProvider('imageSizes')]
    public function testARequestedShapeGoesToASizeTheHiveRenders(array $options, array $expected): void
    {
        $captured = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = json_decode((string) $opts['body'], true);

            return new MockResponse((string) json_encode(['output' => [['url' => 'https://img.example/out.png']]]));
        });
        $keys = $this->createStub(ProviderKeyStore::class);
        $keys->method('getKey')->willReturn('test-key');

        (new TheHiveProvider($client, new NullLogger(), $keys))->generateImage('a cat', $options);

        self::assertSame($expected, $captured['input']['image_size']);
    }
}
