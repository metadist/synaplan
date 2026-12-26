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
    private const NAMES = [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_NAME_RELATIVE];
    private const SKIPPED = [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT];

    public function testNoTestBuildsATestClassByHand(): void
    {
        $root = \dirname(__DIR__);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            foreach (self::handBuilt((string) file_get_contents($file->getPathname())) as $line => $name) {
                $found[] = sprintf('%s:%d  new %s', substr($file->getPathname(), \strlen($root) + 1), $line, $name);
            }
        }

        self::assertSame([], $found, "A test class is built by hand. PHPUnit will not call its tearDown(); move the shared helper to tests/Support or a trait:\n  ".implode("\n  ", $found));
    }

    public function testAHandBuiltTestClassIsFoundWhereverItsNameStands(): void
    {
        self::assertSame([1 => 'PlatformCapabilityInventoryTest'], self::handBuilt('<?php $host = new PlatformCapabilityInventoryTest(\'testName\');'));
        self::assertSame([1 => '\App\Tests\Unit\SomeTest'], self::handBuilt('<?php $host = new \App\Tests\Unit\SomeTest ();'));
        self::assertSame([3 => 'Unit\SomeTest'], self::handBuilt("<?php\n\$host = new // the helper lives there\n    Unit\\SomeTest(\n    'testName',\n);"), 'the name may stand on the line after `new`');
        self::assertSame([1 => 'SomeTest'], self::handBuilt('<?php $host = new SomeTest;'), 'with or without arguments');
    }

    public function testWhatOnlyLooksLikeOneIsLeftAlone(): void
    {
        self::assertSame([], self::handBuilt('<?php $tester = new CommandTester($command);'));
        self::assertSame([], self::handBuilt('<?php $latest = new Latest($this->newTest());'));
        self::assertSame([], self::handBuilt('<?php final class PlatformCapabilityInventoryTest extends TestCase {}'));
        self::assertSame([], self::handBuilt('<?php $double = new class(\'x\') extends SomeTest {};'), 'an anonymous class is no hand-built test');
        self::assertSame([], self::handBuilt("<?php // \$host = new SomeTest('x');\n/** new SomeTest() */\n\$text = 'new SomeTest()';"), 'a comment or a text is not code');
    }

    /**
     * @return array<int, string> the test classes a file builds with `new`, by line
     */
    private static function handBuilt(string $code): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $token): bool => !$token->is(self::SKIPPED)));
        $found = [];
        foreach ($tokens as $index => $token) {
            $name = $tokens[$index + 1] ?? null;
            if ($token->is(\T_NEW) && null !== $name && $name->is(self::NAMES) && str_ends_with($name->text, 'Test')) {
                $found[$name->line] = $name->text;
            }
        }

        return $found;
    }
}
