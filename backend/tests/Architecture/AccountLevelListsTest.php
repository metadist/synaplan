<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Model\AccountLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The account levels are listed in one class, {@see AccountLevel}. No other
 * file under src/ writes a list of two or more level codes: it names a
 * constant of the registry instead (`AccountLevel::PAID`, `::ASSIGNABLE`,
 * …). Then a level that is added to the registry is known everywhere, in
 * the code and in every OpenAPI enum.
 *
 * What counts is an array literal with two or more level codes as plain
 * elements, such as `['PRO', 'TEAM']`. Not counted: a map keyed by level
 * (`['PRO' => $price]`), which holds data per level, and the arms of a
 * `match`. Those are checked by people: a `match` on a level needs a
 * default that is right for a paid level it does not name.
 *
 * A hit is fixed by using the registry, never by listing the file here.
 */
final class AccountLevelListsTest extends TestCase
{
    private const REGISTRY = 'Model/AccountLevel.php';

    /**
     * Files under src/ that may list level codes besides the registry. Empty.
     *
     * @var list<string>
     */
    private const ALLOWED = [];

    /** Guard against a pass because the scan read nothing (3,262 files on 2026-12-11). */
    private const MIN_EXPECTED_FILES = 1000;

    public function testNoFileOutsideTheRegistryListsLevelCodes(): void
    {
        $root = dirname(__DIR__, 2).'/src';
        $skipped = [self::REGISTRY, ...self::ALLOWED];
        $hits = [];
        $scanned = 0;

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        // Tokenize every PHP file once and collect the lines that list level codes.
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }
            ++$scanned;
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if (in_array($relative, $skipped, true)) {
                continue;
            }
            foreach (self::levelLists((string) file_get_contents($file->getPathname())) as $line) {
                $hits[] = $relative.':'.$line;
            }
        }

        self::assertGreaterThan(self::MIN_EXPECTED_FILES, $scanned, 'The scan read too few files to mean anything.');
        self::assertSame([], $hits, 'A list of level codes outside '.self::REGISTRY.'. Use a constant of AccountLevel instead.');
    }

    public function testTheRegistryItselfIsSeenByTheScan(): void
    {
        $registry = dirname(__DIR__, 2).'/src/'.self::REGISTRY;

        self::assertNotSame([], self::levelLists((string) file_get_contents($registry)));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function snippets(): iterable
    {
        yield 'a list in a call' => ['in_array($level, [\'PRO\', \'TEAM\', \'BUSINESS\'], true);', 1];
        yield 'a constant list' => ['const LEVELS = [self::FREE, \'PRO\', \'TEAM\'];', 1];
        yield 'the long array syntax' => ['$levels = array("NEW", "ADMIN");', 1];
        yield 'an OpenAPI enum' => ['#[OA\Property(property: \'level\', enum: [\'NEW\', \'PRO\'])] function f(): void {}', 1];
        yield 'a list inside a map' => ['$schema = [\'enum\' => [\'PRO\', \'TEAM\']];', 1];
        yield 'two lists' => ['$a = [\'NEW\', \'PRO\']; $b = [\'TEAM\', \'ADMIN\'];', 2];
        yield 'one level code' => ['in_array($level, [\'NEW\', \'ANONYMOUS\'], true);', 0];
        yield 'the registry constant' => ['in_array($level, AccountLevel::PAID, true);', 0];
        yield 'a spread of the registry and one code' => ['const UNLOCKED = [...AccountLevel::PAID, \'ADMIN\'];', 0];
        yield 'a map keyed by level' => ['$prices = [\'PRO\' => $pro, \'TEAM\' => $team];', 0];
        yield 'the arms of a match' => ['$cap = match ($level) { \'PRO\' => 2, \'TEAM\', \'BUSINESS\' => 4, default => 1 };', 0];
        yield 'arguments of a call' => ['$this->grant(\'PRO\', \'TEAM\');', 0];
        yield 'array reads' => ['$a = [$plans[\'PRO\'], $plans[\'TEAM\']];', 0];
        yield 'other words' => ['$statuses = [\'active\', \'trialing\', \'pro\'];', 0];
    }

    #[DataProvider('snippets')]
    public function testTheScanCountsListsOfLevelCodesOnly(string $code, int $lists): void
    {
        self::assertCount($lists, self::levelLists('<?php '.$code));
    }

    /**
     * The line of each array literal that holds two or more level codes as
     * plain elements. A code that is a key, an argument or part of an
     * expression is not an element of a list.
     *
     * @return list<int>
     */
    private static function levelLists(string $code): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($code),
            static fn (\PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $open = [\ord('['), \ord('('), \ord('{'), \T_ATTRIBUTE, \T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES];
        $close = [\ord(']'), \ord(')'), \ord('}')];
        $separators = [\ord('['), \ord('('), \ord(',')];
        $ends = [\ord(','), \ord(']'), \ord(')')];

        $lines = [];
        /** @var list<array{array: bool, codes: int, line: int}> $stack every bracket that is still open */
        $stack = [];
        // Walk the brackets. Only `[` and `array(` open a frame that counts codes.
        foreach ($tokens as $index => $token) {
            if (in_array($token->id, $open, true)) {
                $isArray = \ord('[') === $token->id
                    || (\ord('(') === $token->id && \T_ARRAY === ($tokens[$index - 1]->id ?? null));
                $stack[] = ['array' => $isArray, 'codes' => 0, 'line' => $token->line];
                continue;
            }
            if (in_array($token->id, $close, true)) {
                $frame = array_pop($stack);
                if (null !== $frame && $frame['array'] && $frame['codes'] >= 2) {
                    $lines[] = $frame['line'];
                }
                continue;
            }

            $top = array_key_last($stack);
            if (null === $top || !$stack[$top]['array'] || \T_CONSTANT_ENCAPSED_STRING !== $token->id) {
                continue;
            }
            $isElement = in_array($tokens[$index - 1]->id ?? null, $separators, true)
                && in_array($tokens[$index + 1]->id ?? null, $ends, true);
            if ($isElement && in_array(substr($token->text, 1, -1), AccountLevel::CODES, true)) {
                ++$stack[$top]['codes'];
            }
        }

        sort($lines);

        return $lines;
    }
}
