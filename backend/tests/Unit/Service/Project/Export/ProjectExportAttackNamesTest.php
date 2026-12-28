<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Export;

use App\Service\Project\Export\ProjectExportNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Names made to leave their folder, to hide what they are, or to be lost when the ZIP is unpacked. */
final class ProjectExportAttackNamesTest extends TestCase
{
    private const DEVICE_OF_WINDOWS = '/^(?:con|prn|aux|nul|com[1-9¹²³]|lpt[1-9¹²³])(?:[ .]|$)/iu';

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function hostileNames(): iterable
    {
        yield 'a way out behind a blank' => [' ../../../etc/cron.d/x'];
        yield 'a way out held apart by signs that are not seen' => [".\u{200B}./.\u{2060}./x"];
        yield 'two dots held apart by a sign that is not seen' => [".\u{200B}."];
        yield 'a way out in bytes that are too long for UTF-8' => ["\xC0\xAE\xC0\xAE\xC0\xAFx"];
        yield 'dots and blanks' => ['. . .'];
        yield 'more dots than a name may be long' => [str_repeat('.', 300).'x'];
        yield 'a share of another machine' => ['\\\\server\\share\\x.txt'];
        yield 'a second stream of a file' => ['plan.pdf:hidden.exe:$DATA'];
        yield 'a zero byte before the extension' => ["plan.pdf\0.exe"];
        yield 'an extension that is written backwards' => ["plan\u{202E}fdp.exe\u{202C}"];
        yield 'separators of lines and paragraphs' => ["a\u{2028}b\u{2029}c\u{85}d.txt"];
        yield 'a device behind a sign that is not seen' => ["\u{200E}CON\u{200B}.txt"];
        yield 'a device before blanks that are cut off' => ['nul'.str_repeat(' ', 300).'x'];
        yield 'a device before a zero byte' => ["AUX\0.txt"];
        yield 'a device with a raised number' => ["com\u{B9}.log"];
        yield 'a device before a dot that is cut off' => ['LPT1.'];
        yield 'letters of four bytes in the name and the extension' => [str_repeat("\u{10330}", 100).'.'.str_repeat("\u{10331}", 15)];
        yield 'an emoji that is cut in the middle' => [str_repeat("\u{1F469}\u{200D}\u{1F373}", 60).'.jpg'];
        yield 'an accent without a letter' => ["\u{308}\u{301}.txt"];
    }

    #[DataProvider('hostileNames')]
    public function testAHostileNameIsOneSafeNameInItsFolder(string $name): void
    {
        $names = new ProjectExportNames();
        $group = $names->group($name);

        $this->assertIsSafeIn('files', $group);
        $this->assertIsSafeIn($group, $names->path($group, $name, 'file'));
        $this->assertIsSafeIn('chats', $names->path('chats', $name, 'Chat', '.md'));
    }

    public function testNoHostileNameTakesThePlaceOfAnother(): void
    {
        $names = new ProjectExportNames();
        $paths = [];
        foreach (self::hostileNames() as [$name]) {
            $paths[] = $names->group($name);
        }
        foreach (self::hostileNames() as [$name]) {
            $paths[] = $names->path('files', $name, 'file');
            $paths[] = $names->path('files', mb_strtoupper(mb_scrub($name)), 'file');
        }

        self::assertCount(\count($paths), array_unique(array_map(self::onDisk(...), $paths)));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function namesThatAreOneOnADisk(): iterable
    {
        yield 'a soft hyphen between a letter and its dots' => ["\u{E4}.txt", "a\u{AD}\u{308}.txt"];
        yield 'a blank without width between a letter and its dots' => ["\u{F6}.txt", "o\u{200B}\u{308}.txt"];
        yield 'a letter whose capital is written with two signs' => ["\u{390}.txt", "\u{3AA}\u{301}.txt"];
    }

    /** A disk of macOS ignores case and how a letter is composed: the second file would overwrite the first. */
    #[DataProvider('namesThatAreOneOnADisk')]
    public function testTwoNamesThatAreOneOnADiskGetANumber(string $one, string $other): void
    {
        $names = new ProjectExportNames();

        self::assertNotSame(
            self::onDisk($names->path('files', $one, 'file')),
            self::onDisk($names->path('files', $other, 'file')),
        );
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function namesMacOsDoesNotUnpack(): iterable
    {
        yield 'a sign Unicode has not given out' => ["plan\u{378}.pdf"];
        yield 'a sign that is none' => ["plan\u{FFFF}.pdf"];
        yield 'what macOS keeps of a file on a foreign disk' => ['._plan.pdf'];
    }

    /**
     * The disk refuses a sign that has no meaning yet. The unpacker stops there, so every file behind it is
     * missing too. A name with `._` in front is taken for what belongs to another file and dropped without a word.
     */
    #[DataProvider('namesMacOsDoesNotUnpack')]
    public function testANameThatMacOsDoesNotUnpackIsChanged(string $name): void
    {
        $names = new ProjectExportNames();

        foreach ([$names->group($name), $names->path('files', $name, 'file'), $names->path('chats', $name, 'Chat', '.md')] as $path) {
            self::assertDoesNotMatchRegularExpression('/\p{Cn}|\/\._/u', $path);
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function consolesOfWindows(): iterable
    {
        yield 'what is typed' => ['CONIN$'];
        yield 'what is shown, with an extension' => ['conout$.txt'];
    }

    #[DataProvider('consolesOfWindows')]
    public function testTheConsoleIsADeviceOfWindowsToo(string $name): void
    {
        self::assertSame('files/_'.$name, (new ProjectExportNames())->path('files', $name, 'file'));
    }

    private function assertIsSafeIn(string $folder, string $path): void
    {
        self::assertStringStartsWith($folder.'/', $path);
        $name = substr($path, \strlen($folder) + 1);
        self::assertTrue(mb_check_encoding($name, 'UTF-8'));
        self::assertDoesNotMatchRegularExpression('/[\/\\\\:*?"<>|]/', $name);
        self::assertDoesNotMatchRegularExpression('/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $name);
        self::assertDoesNotMatchRegularExpression('/^ |[ .]$|^$/', $name);
        self::assertDoesNotMatchRegularExpression(self::DEVICE_OF_WINDOWS, $name);
        self::assertLessThanOrEqual(255, \strlen($name));
    }

    /** What a disk compares that ignores case and how a letter is composed. */
    private static function onDisk(string $path): string
    {
        $folded = mb_convert_case((string) \Normalizer::normalize($path, \Normalizer::FORM_D), \MB_CASE_FOLD, 'UTF-8');

        return (string) \Normalizer::normalize($folded, \Normalizer::FORM_D);
    }
}
