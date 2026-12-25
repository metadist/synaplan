<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A test does not build another test class by hand to borrow its helpers.
 *
 * PHPUnit calls `setUp()` and `tearDown()` only on the instances it runs
 * itself. A helper of a hand-built instance that changes something global
 * (an environment variable, a clock, a container) is never undone: one such
 * pair left `MAILER_DSN` empty for every test that ran after it in the same
 * process (#4146). What two test classes share goes into `tests/Support`
 * or a trait, or the tests move into the class that owns the helper.
 */
final class NoHandBuiltTestCaseTest extends TestCase
{
    /** `new SomethingTest(` with or without a namespace in front. */
    private const HAND_BUILT = '/\bnew\s+\\\\?(?:[A-Za-z_][A-Za-z0-9_]*\\\\)*[A-Za-z_][A-Za-z0-9_]*Test\s*\(/';

    public function testNoTestBuildsATestClassByHand(): void
    {
        $root = \dirname(__DIR__);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension() || __FILE__ === $file->getPathname()) {
                continue;
            }
            foreach (file($file->getPathname(), \FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
                if (1 === preg_match(self::HAND_BUILT, $line)) {
                    $found[] = sprintf('%s:%d  %s', substr($file->getPathname(), \strlen($root) + 1), $index + 1, trim($line));
                }
            }
        }

        self::assertSame([], $found, "A test class is built by hand. PHPUnit will not call its tearDown(); move the shared helper to tests/Support or a trait:\n  ".implode("\n  ", $found));
    }

    public function testThePatternFindsAHandBuiltTestClass(): void
    {
        self::assertSame(1, preg_match(self::HAND_BUILT, '$host = new PlatformCapabilityInventoryTest(\'testName\');'));
        self::assertSame(1, preg_match(self::HAND_BUILT, '$host = new \App\Tests\Unit\SomeTest ();'));
        self::assertSame(0, preg_match(self::HAND_BUILT, '$tester = new CommandTester($command);'));
        self::assertSame(0, preg_match(self::HAND_BUILT, '$latest = new Latest($this->newTest());'));
        self::assertSame(0, preg_match(self::HAND_BUILT, 'final class PlatformCapabilityInventoryTest extends TestCase'));
    }
}
