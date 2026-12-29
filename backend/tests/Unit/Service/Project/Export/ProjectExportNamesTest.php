<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Export;

use App\Service\Project\Export\ProjectExportNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectExportNamesTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function names(): iterable
    {
        yield 'umlauts stay' => ['Küchenübersicht größer.pdf', 'files/Küchenübersicht größer.pdf'];
        yield 'a decomposed umlaut is composed' => ["Ku\u{0308}che.pdf", 'files/Küche.pdf'];
        yield 'a slash' => ['Plan 1/2.pdf', 'files/Plan 1-2.pdf'];
        yield 'a way out of the folder' => ['../../etc/passwd', 'files/..-..-etc-passwd'];
        yield 'a way out on Windows' => ['..\\..\\boot.ini', 'files/..-..-boot.ini'];
        yield 'an absolute path' => ['/etc/passwd', 'files/-etc-passwd'];
        yield 'a drive' => ['C:\\x.txt', 'files/C--x.txt'];
        yield 'only dots' => ['..', 'files/file'];
        yield 'one dot' => ['.', 'files/file'];
        yield 'nothing' => ['', 'files/file'];
        yield 'only blanks' => [" \t ", 'files/file'];
        yield 'a zero byte and a line break' => ["a\0b\nc.txt", 'files/a b c.txt'];
        yield 'text that runs backwards' => ["invoice\u{202E}fdp.exe", 'files/invoicefdp.exe'];
        yield 'a device of Windows' => ['CON', 'files/_CON'];
        yield 'a device with an extension' => ['aux.txt', 'files/_aux.txt'];
        yield 'a device with two extensions' => ['com1.tar.gz', 'files/_com1.tar.gz'];
        yield 'no device' => ['console.log', 'files/console.log'];
        yield 'a dot at the end' => ['Report. ', 'files/Report'];
        yield 'a hidden file' => ['.gitignore', 'files/.gitignore'];
        yield 'broken UTF-8' => ["a\xFFb.txt", 'files/a-b.txt'];
        yield 'an emoji of several signs' => ["👩\u{200D}🍳.jpg", "files/👩\u{200D}🍳.jpg"];
    }

    #[DataProvider('names')]
    public function testANameStaysInItsFolderAndCanBeUnpackedEverywhere(string $name, string $expected): void
    {
        self::assertSame($expected, (new ProjectExportNames())->path('files', $name, 'file'));
    }

    public function testTwoNamesThatDifferOnlyInCaseOrNotAtAllGetANumber(): void
    {
        $names = new ProjectExportNames();

        self::assertSame('files/Offer.pdf', $names->path('files', 'Offer.pdf', 'file'));
        self::assertSame('files/offer (2).pdf', $names->path('files', 'offer.pdf', 'file'));
        self::assertSame('files/Offer (3).pdf', $names->path('files', 'Offer.pdf', 'file'));
        self::assertSame('files/offer (2) (2).pdf', $names->path('files', 'offer (2).pdf', 'file'));
        self::assertSame('files/STRASSE.txt', $names->path('files', 'STRASSE.txt', 'file'));
        self::assertSame('files/straße (2).txt', $names->path('files', 'straße.txt', 'file'));
        self::assertSame('other/Offer.pdf', $names->path('other', 'Offer.pdf', 'file'));
    }

    public function testAGroupHasOneFolderAndTwoGroupsHaveTwo(): void
    {
        $names = new ProjectExportNames();

        self::assertSame('files', $names->group(''));
        self::assertSame('files/Offers', $names->group('Offers'));
        self::assertSame('files/offers (2)', $names->group('offers'));
        self::assertSame('files/Offers', $names->group('Offers'));
        self::assertSame('files/a-b', $names->group('a/b'));
        self::assertSame('files/group', $names->group('..'));
        self::assertSame('files/offers (3)', $names->path('files', 'offers', 'file'), 'a file does not take the place of a folder');
    }

    public function testALongNameIsCutAndKeepsItsExtension(): void
    {
        $path = (new ProjectExportNames())->path('files', str_repeat('ü', 400).'.pdf', 'file');

        self::assertLessThanOrEqual(200, \strlen(basename($path)));
        self::assertTrue(mb_check_encoding($path, 'UTF-8'));
        self::assertStringEndsWith('ü.pdf', $path);
    }

    public function testAPathIsShortEnoughForWindowsToUnpackIt(): void
    {
        $names = new ProjectExportNames();
        $folder = $names->group(str_repeat('Angebote und Rechnungen ', 3));
        $paths = [
            $names->path($folder, str_repeat('Protokoll der Besprechung ', 12).'.pdf', 'file'),
            $names->path($folder, str_repeat('Protokoll der Besprechung ', 12).'.pdf', 'file'),
            $names->path($folder, str_repeat('🏡', 120).'.jpg', 'file'),
            $names->path('chats', str_repeat('Wie groß wird die Küche? ', 12), 'Chat', '.md'),
        ];

        self::assertSame('files/Angebote und Rechnungen Angebote und Rechn', $folder);
        foreach ($paths as $path) {
            self::assertLessThanOrEqual(150, self::units($path), $path);
            self::assertTrue(mb_check_encoding($path, 'UTF-8'));
        }
        self::assertStringEndsWith(' (2).pdf', $paths[1]);
        self::assertStringEndsWith('🏡.jpg', $paths[2]);
        self::assertStringEndsWith('.md', $paths[3]);
    }

    public function testALengthIsCountedInSignsAndNotInBytes(): void
    {
        $name = str_repeat('見積書', 20);

        self::assertSame('files/'.$name.'.pdf', (new ProjectExportNames())->path('files', $name.'.pdf', 'file'));
    }

    public function testACutLeavesNoHalfEmojiAndNoBrokenLetter(): void
    {
        $names = new ProjectExportNames();
        $cook = "👩\u{200D}🍳";

        self::assertSame('files/'.str_repeat('a', 129).'👩.jpg', $names->path('files', str_repeat('a', 129).$cook.$cook.'.jpg', 'file'));
        self::assertSame('files/'.str_repeat('a', 131).'À.jpg', $names->path('files', str_repeat('a', 131).'À'.str_repeat('b', 60).'.jpg', 'file'));
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string, 2: string}>
     */
    public static function archives(): iterable
    {
        yield 'the project' => ['Häuschen 🏡 Umbau: Plan/2027', null, 'Häuschen 🏡 Umbau- Plan-2027'];
        yield 'the files without a group' => ['Umbau', '', 'Umbau'];
        yield 'one group' => ['Umbau', 'Angebote', 'Umbau - Angebote'];
        yield 'no name left' => ['..', null, 'project'];
        yield 'a device of Windows' => ['NUL', null, '_NUL'];
        yield 'a long project' => [str_repeat('Umbau ', 20), null, 'Umbau Umbau Umbau Umbau Umbau Umbau Umbau Umbau Umbau Umbau'];
        yield 'a long project and a long group' => [str_repeat('Umbau ', 20), str_repeat('Angebote ', 8), 'Umbau Umbau Umbau Umbau Umbau Umbau - Angebote Angebote An'];
    }

    #[DataProvider('archives')]
    public function testTheZipHasANameWindowsCanMakeAFolderOf(string $project, ?string $group, string $expected): void
    {
        $name = ProjectExportNames::archive($project, $group);

        self::assertSame($expected, $name);
        self::assertLessThanOrEqual(60, self::units($name));
    }

    private static function units(string $text): int
    {
        return intdiv(\strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    public function testManyFilesWithOneNameTakeNoLonger(): void
    {
        $names = new ProjectExportNames();
        $paths = [];
        for ($i = 0; $i < 20000; ++$i) {
            $paths[$names->path('files', 'image.png', 'file')] = true;
        }

        self::assertCount(20000, $paths);
        self::assertArrayHasKey('files/image (20000).png', $paths);
    }
}
