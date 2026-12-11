<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Tests\Architecture\Support\CodeNotesOffenders;
use App\Tests\Architecture\Support\SourceNotes;
use PHPUnit\Framework\TestCase;

/**
 * The notes ledger: code under src/ carries the notes docs/CODE_NOTES.md asks
 * for. An intro above each class, interface, trait and enum. A method note
 * above each public method with a body of more than 5 lines and above each
 * method of 30 lines or more. A block note inside each method of 30 lines or
 * more.
 *
 * codeNotesBaseline.json lists the files that did not meet the rule when it
 * came in. A listed file is exempt as a whole until it leaves the list. A
 * file that is not listed must meet the rule, so a new file always does, and
 * so does a file that was moved or renamed. A listed file that meets the rule
 * fails the stale-entry test, which prints the line to delete.
 *
 * The ledger only shrinks. UPDATE_CODE_NOTES=1 drops the entries that are
 * done and never adds one; a missing ledger file is an empty ledger. The
 * frontend twin is tests/unit/architecture/codeNotes.spec.ts, and
 * scripts/notes-only-diff.mjs lets both ledgers lose entries and nothing else.
 */
final class CodeNotesTest extends TestCase
{
    private const LEDGER = __DIR__.'/codeNotesBaseline.json';

    private const LEDGER_COMMENT = 'Code notes ledger (tests/Architecture/CodeNotesTest.php). The files under src/ that miss a note asked for by docs/CODE_NOTES.md. A listed file is exempt until it leaves the list. Entries are only removed, never added: UPDATE_CODE_NOTES=1 drops the ones that are done.';

    /** Guard against a vacuous pass if the scan breaks (3,276 files on 2026-12-11). */
    private const MIN_EXPECTED_FILES = 2000;

    public function testEveryFileOffTheLedgerHasItsNotes(): void
    {
        $unlisted = array_diff_key($this->offenders(), array_flip($this->ledger()));

        $report = [];
        foreach ($unlisted as $file => $missing) {
            $report[] = $file."\n    ".implode("\n    ", $missing);
        }

        $this->assertSame([], $report, sprintf(
            "Code without its notes (docs/CODE_NOTES.md):\n  %s\n\nWrite the notes. The ledger lists only the files that had none when the rule came in; do not add to it.",
            implode("\n  ", $report),
        ));
    }

    public function testLedgerHasNoStaleEntries(): void
    {
        $stale = array_diff($this->ledger(), array_keys($this->offenders()));

        $this->assertSame([], array_values($stale), sprintf(
            "These files have their notes now, or are gone. Delete their lines from codeNotesBaseline.json in the same PR; the ledger only shrinks. UPDATE_CODE_NOTES=1 does it for you.\n%s",
            implode("\n", array_map(static fn (string $file): string => sprintf('        "%s",', $file), $stale)),
        ));
    }

    public function testAnUpdateDropsEntriesAndNeverAddsOne(): void
    {
        $ledger = ['src/A.php', 'src/B.php', 'src/C.php'];

        $this->assertSame(['src/A.php', 'src/C.php'], self::shrunk($ledger, ['src/C.php', 'src/New.php', 'src/A.php']), 'B has its notes and leaves; New was never listed and stays out.');
        $this->assertSame([], self::shrunk([], ['src/New.php']), 'An empty ledger stays empty.');
    }

    public function testAClassAnInterfaceATraitAndAnEnumNeedAnIntro(): void
    {
        // One declaration with an intro, four without, and two things that
        // only look like a declaration: `self::class` and an anonymous class.
        $missing = SourceNotes::missingIn(<<<'PHP'
            <?php
            namespace App\Service;

            /**
             * Adds up the lines of an invoice.
             */
            #[AsService(tags: ['a', 'b'])]
            final readonly class Noted
            {
            }

            /**
             * @template T
             */
            interface TagsOnly
            {
            }

            // An intro is a doc comment.
            trait PlainComment
            {
            }

            enum Bare: string
            {
                case A = 'a';
            }

            final class User
            {
                public function make(): object
                {
                    $name = self::class;

                    return new class() {
                    };
                }
            }
            PHP);

        $this->assertSame([
            'line 15: TagsOnly has no intro',
            'line 20: PlainComment has no intro',
            'line 24: Bare has no intro',
            'line 29: User has no intro',
        ], $missing, 'An anonymous class and Foo::class are not declarations.');
    }

    public function testAPublicMethodOverFiveBodyLinesAndEveryLongMethodNeedAMethodNote(): void
    {
        // %1$s is a body of five statements, %2$s one of six, and %3$s fills
        // a method up to 30 lines.
        $missing = SourceNotes::missingIn(sprintf(
            <<<'PHP'
                <?php
                /**
                 * A sample.
                 */
                final class Sample
                {
                    public function five(): void
                    {
                %1$s    }

                    public function six(): void
                    {
                %2$s    }

                    function implicitlyPublic(): void
                    {
                %2$s    }

                    /**
                     * Counts to six.
                     */
                    #[\Override]
                    public static function noted(): void
                    {
                %2$s    }

                    /**
                     * @return void
                     */
                    public function tagsOnly(): void
                    {
                %2$s    }

                    public function sixWithNotesInside(): void
                    {
                        // The note lines are not code and do not count.
                %1$s    }

                    private function shortAndPrivate(): void
                    {
                %2$s    }

                    protected function longAndProtected(): void
                    {
                        // A block note.
                %3$s    }
                }
                PHP,
            self::statements(5),
            self::statements(6),
            self::statements(SourceNotes::LONG_METHOD_LINES - 3),
        ));

        $this->assertSame([
            'line 16: Sample::six() has no method note',
            'line 26: Sample::implicitlyPublic() has no method note',
            'line 53: Sample::tagsOnly() has no method note',
            'line 83: Sample::longAndProtected() has no method note',
        ], $missing);
    }

    public function testAMethodOfThirtyLinesNeedsABlockNoteInside(): void
    {
        $method = static fn (string $name, string $inside, int $statements): string => sprintf(
            "    /**\n     * A sample.\n     */\n    private function %s(): void\n    {\n%s%s    }\n\n",
            $name,
            $inside,
            self::statements($statements),
        );
        $long = SourceNotes::LONG_METHOD_LINES - 3;

        // Each method has its method note and 30 lines of code, twentyNine
        // has 29. They differ in the comment inside.
        $missing = SourceNotes::missingIn(
            "<?php\n/**\n * A sample.\n */\nfinal class Sample\n{\n"
            .$method('bare', '', $long)
            .$method('twentyNine', '', $long - 1)
            .$method('noted', "        // Fills the list.\n", $long)
            .$method('blockComment', "        /* Not a line of its own kind. */\n", $long)
            .$method('trailing', "        \$y = 2; // A note shares no line with code.\n", $long - 1)
            .$method('instruction', "        // @phpstan-ignore-next-line\n        // TODO write this\n", $long)
            ."}\n"
        );

        $this->assertSame([
            'line 10: Sample::bare() has 30 lines and no block note inside',
            'line 112: Sample::blockComment() has 30 lines and no block note inside',
            'line 147: Sample::trailing() has 30 lines and no block note inside',
            'line 181: Sample::instruction() has 30 lines and no block note inside',
        ], $missing);
    }

    public function testATagAToolInstructionAndAReminderAreNotNotes(): void
    {
        foreach (['/** Adds up. */', "/**\n * @see Foo\n *\n * Adds up.\n */", '// Adds up, then {@see Foo} rounds.', '// 3 tries, then the caller gives up'] as $note) {
            $this->assertTrue(SourceNotes::saysSomething($note), $note);
        }
        foreach (['/** @var list<string> */', "/**\n * @param int \$a the first\n *\n * @return int\n */", '/** {@inheritdoc} */', '// @phpstan-ignore-next-line', '// phpcs:ignore', '// TODO: write this', '// ---', '//'] as $comment) {
            $this->assertFalse(SourceNotes::saysSomething($comment), $comment);
        }
    }

    /**
     * What an update keeps of the ledger: the listed files that still miss a
     * note, in order. A file that was never listed cannot get in this way.
     *
     * @param list<string> $ledger
     * @param list<string> $offenders
     *
     * @return list<string>
     */
    private static function shrunk(array $ledger, array $offenders): array
    {
        $kept = array_values(array_intersect($ledger, $offenders));
        sort($kept);

        return $kept;
    }

    private static function statements(int $count): string
    {
        return str_repeat("        \$x = 1;\n", $count);
    }

    /**
     * Every file under src/ that misses a note, with what it misses. Scans
     * once per process and, with UPDATE_CODE_NOTES=1, shrinks the ledger file.
     *
     * @return array<string, list<string>>
     */
    private function offenders(): array
    {
        static $cache = null;
        if (null !== $cache) {
            return $cache;
        }

        $measured = CodeNotesOffenders::measure(dirname(__DIR__, 2));
        $this->assertGreaterThanOrEqual(self::MIN_EXPECTED_FILES, $measured['scanned'], 'The src/ scan found suspiciously few files.');
        $cache = $measured['files'];

        if ('1' === getenv('UPDATE_CODE_NOTES') && is_file(self::LEDGER)) {
            $this->writeLedger(self::shrunk($this->ledger(), array_keys($cache)));
        }

        return $cache;
    }

    /**
     * The listed files. A missing ledger file means the list is empty: the
     * rule then holds for every file.
     *
     * @return list<string>
     */
    private function ledger(): array
    {
        if (!is_file(self::LEDGER)) {
            return [];
        }
        $json = file_get_contents(self::LEDGER);
        $this->assertNotFalse($json);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $files = $decoded['files'] ?? null;
        $this->assertIsList($files, 'codeNotesBaseline.json holds its paths in "files".');
        $this->assertContainsOnlyString($files);

        return $files;
    }

    /**
     * @param list<string> $files
     */
    private function writeLedger(array $files): void
    {
        $payload = ['_comment' => self::LEDGER_COMMENT, 'files' => $files];

        file_put_contents(self::LEDGER, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }
}
