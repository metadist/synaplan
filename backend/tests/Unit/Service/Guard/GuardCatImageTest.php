<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Guard;

use App\Service\File\UserUploadPathBuilder;
use App\Service\Guard\GuardCatImage;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class GuardCatImageTest extends TestCase
{
    private string $dir;
    private string $source;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/guard-cat-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/resources', 0777, true);
        $this->source = $this->dir.'/resources/cat-1.jpg';
        file_put_contents($this->source, 'jpeg');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function testThePictureIsPublishedOnceAndReused(): void
    {
        $images = $this->images(new ArrayAdapter());

        $first = $images->publicUrl($this->source, 2);
        $second = $images->publicUrl($this->source, 2);

        self::assertNotNull($first);
        self::assertStringStartsWith('https://app.test/api/v1/files/uploads/', $first);
        self::assertSame($first, $second);
        self::assertCount(1, glob($this->dir.'/uploads/*/*/*/*/*/*') ?: []);
    }

    public function testACopyThatWentMissingIsMadeAgain(): void
    {
        $images = $this->images(new ArrayAdapter());
        $first = (string) $images->publicUrl($this->source, 2);
        unlink($this->dir.'/uploads/'.substr($first, strlen('https://app.test/api/v1/files/uploads/')));

        $second = $images->publicUrl($this->source, 2);

        self::assertNotNull($second);
        self::assertNotSame($first, $second);
    }

    public function testWithoutAPublicUrlThereIsNoPicture(): void
    {
        $images = new GuardCatImage(new ArrayAdapter(), new UserUploadPathBuilder(), new NullLogger(), $this->dir.'/uploads', '');

        self::assertNull($images->publicUrl($this->source, 2));
    }

    private function images(ArrayAdapter $cache): GuardCatImage
    {
        return new GuardCatImage($cache, new UserUploadPathBuilder(), new NullLogger(), $this->dir.'/uploads', 'https://app.test/');
    }
}
