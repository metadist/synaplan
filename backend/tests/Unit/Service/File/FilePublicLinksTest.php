<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\File;
use App\Entity\FileLink;
use App\Repository\FileLinkRepository;
use App\Repository\FileRepository;
use App\Repository\ModerationBlockRepository;
use App\Service\File\FilePublicLinks;
use PHPUnit\Framework\TestCase;

/**
 * A public link opens one file for anyone with its token, until it ends,
 * and only while the file still belongs to the person who made the link.
 */
final class FilePublicLinksTest extends TestCase
{
    private const TOKEN = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

    public function testANewLinkHasALongRandomTokenAndAnEnd(): void
    {
        $links = $this->createMock(FileLinkRepository::class);
        $links->expects(self::once())->method('replace');

        $link = $this->service($links)->open($this->file(5, 7), 7);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $link->getToken());
        self::assertSame(7, $link->getUserId());
        self::assertEqualsWithDelta(time() + 7 * 86400, $link->getExpires(), 5);
    }

    public function testZeroDaysMakesALinkWithoutAnEndAndTooManyDaysAreCapped(): void
    {
        $service = $this->service($this->createStub(FileLinkRepository::class));

        self::assertNull($service->open($this->file(5, 7), 0)->getExpires());
        self::assertEqualsWithDelta(time() + 365 * 86400, $service->open($this->file(5, 7), 9999)->getExpires(), 5);
    }

    public function testAnOpenLinkServesItsFile(): void
    {
        $file = $this->file(5, 7);

        self::assertSame($file, $this->service($this->stubHolding(new FileLink(5, 7, self::TOKEN, time() + 60, time())), $file)->resolve(self::TOKEN));
    }

    /** @return iterable<string, array{string}> */
    public static function notATokenShape(): iterable
    {
        yield 'short' => ['abc'];
        yield 'upper case' => [strtoupper(self::TOKEN)];
        yield 'a path' => ['../../etc/passwd'];
        yield 'empty' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notATokenShape')]
    public function testSomethingThatIsNoTokenIsNotLookedUp(string $token): void
    {
        $links = $this->createMock(FileLinkRepository::class);
        $links->expects(self::never())->method('findByToken');

        self::assertNull($this->service($links)->resolve($token));
    }

    public function testAnEndedLinkServesNothing(): void
    {
        self::assertNull($this->service($this->stubHolding(new FileLink(5, 7, self::TOKEN, time() - 1, time() - 100)), $this->file(5, 7))->resolve(self::TOKEN));
    }

    public function testALinkWhoseFileChangedHandsServesNothingAndIsRemoved(): void
    {
        $links = $this->createMock(FileLinkRepository::class);
        $links->method('findByToken')->willReturn(new FileLink(5, 7, self::TOKEN, null, time()));
        $links->expects(self::once())->method('removeForFile')->with(5);

        self::assertNull($this->service($links, $this->file(5, 8))->resolve(self::TOKEN));
    }

    public function testALinkWhoseFileIsGoneServesNothingAndIsRemoved(): void
    {
        $links = $this->createMock(FileLinkRepository::class);
        $links->method('findByToken')->willReturn(new FileLink(5, 7, self::TOKEN, null, time()));
        $links->expects(self::once())->method('removeForFile')->with(5);

        self::assertNull($this->service($links)->resolve(self::TOKEN));
    }

    public function testTheAddressIsTheWebOriginWithTheToken(): void
    {
        $link = new FileLink(5, 7, self::TOKEN, null, time());

        self::assertSame('https://app.example.com/api/v1/public/files/'.self::TOKEN, $this->service($this->createStub(FileLinkRepository::class))->url($link));
    }

    public function testWithoutAWebOriginTheAddressIsTheAppOrigin(): void
    {
        $link = new FileLink(5, 7, self::TOKEN, null, time());
        $service = new FilePublicLinks($this->createStub(FileLinkRepository::class), $this->createStub(FileRepository::class), ' ', 'https://api.example.com/', $this->createStub(ModerationBlockRepository::class));

        self::assertSame('https://api.example.com/api/v1/public/files/'.self::TOKEN, $service->url($link));
    }

    private function stubHolding(FileLink $link): FileLinkRepository
    {
        $links = $this->createStub(FileLinkRepository::class);
        $links->method('findByToken')->willReturn($link);

        return $links;
    }

    private function service(FileLinkRepository $links, ?File $file = null): FilePublicLinks
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($file);

        return new FilePublicLinks($links, $files, 'https://app.example.com/', 'http://backend', $this->createStub(ModerationBlockRepository::class));
    }

    private function file(int $id, int $owner): File
    {
        $file = $this->createStub(File::class);
        $file->method('getId')->willReturn($id);
        $file->method('getUserId')->willReturn($owner);

        return $file;
    }
}
