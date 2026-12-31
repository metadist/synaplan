<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Tests\Architecture\Support\ChatStores;
use App\Tests\Architecture\Support\StoreFinder;
use App\Tests\Integration\Service\Chat\Erasure\ChatErasureCoverageTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whoever puts something down in Redis, in a file or in Qdrant says what
 * happens to it when a chat is deleted. {@see ChatErasureCoverageTest} asks the
 * same of every table.
 */
final class ChatStoresAreListedTest extends TestCase
{
    /** Plugins the repository ignores: only some checkouts have them. {@see EgressInventoryTest} checks the names. */
    private const LOCAL_PLUGINS = '#^plugins/(?:brogent|synasort|synaads)/#';

    /** @var array<string, string>|null */
    private static ?array $sources = null;

    public static function tearDownAfterClass(): void
    {
        self::$sources = null;
    }

    public function testEveryClassThatStoresSomethingSaysWhatHappensToIt(): void
    {
        self::assertSame([], self::unlisted(self::sources()), <<<'TEXT'
            Nobody has said what happens to this when a chat is deleted. Look at what the class stores, and add it to
            tests/Architecture/Support/ChatStores.php:
            - Text of a chat, or something that is of no use without the chat: delete it in an eraser in
              src/Service/Chat/Erasure/ and name that eraser in GOES.
            - It takes something from a chat and has to stay: KEPT, with the reason. "It expires" counts up to one hour.
            - Nothing a person or the AI wrote in a chat can get there, or the class only reads: UNRELATED. In doubt it is KEPT.
            TEXT);
    }

    public function testEveryCollectionSaysWhatHappensToIt(): void
    {
        self::assertSame([], self::unlistedCollections(self::sources()), 'Nobody has said what happens to this collection of Qdrant when a chat is deleted. Add it to ChatStores::COLLECTIONS with the eraser that deletes its points, or with the reason why they stay.');
    }

    public function testTheListsHoldNothingThatIsGone(): void
    {
        $sources = self::sources();
        // Not every checkout has the plugins next to it.
        $here = array_filter(ChatStores::listed(), static fn (string $class): bool => !str_starts_with($class, 'plugins/') || [] !== preg_grep('#^plugins/#', array_keys($sources)));
        $collections = array_merge(...array_values(array_map(StoreFinder::collections(...), $sources)));

        self::assertSame([], array_values(array_filter($here, static fn (string $class): bool => [] === StoreFinder::ways($sources[$class] ?? ''))), 'These classes are gone or store nothing any more. Take them off the list.');
        self::assertSame([], array_values(array_diff(array_keys(ChatStores::COLLECTIONS), $collections)), 'These collections are gone. Take them off the list.');
        self::assertSame([], array_keys(array_filter(array_count_values(ChatStores::listed()), static fn (int $times): bool => $times > 1)), 'A class is on one list only.');
        self::assertCount(ChatStores::OPEN_CEILING, ChatStores::OPEN, 'ChatStores::OPEN only shrinks. Lower OPEN_CEILING with it, and decide about a new class right away.');
    }

    /** Without this a search that finds nothing any more would stay green. */
    #[DataProvider('newCode')]
    public function testANewClassTurnsTheListRed(string $body, string $way): void
    {
        $new = ['Service/Foo/DraftStore' => '<?php final class DraftStore { '.$body.' }'];

        self::assertSame(['Service/Foo/DraftStore '.$way], self::unlisted($new));
    }

    public function testAnImportedClientIsFoundToo(): void
    {
        self::assertSame([StoreFinder::CACHE], StoreFinder::ways('<?php use Predis\Client; final class DraftStore { private ?Client $client = null; }'));
    }

    /**
     * @return iterable<string, array{string, StoreFinder::*}>
     */
    public static function newCode(): iterable
    {
        yield 'the cache' => ['function __construct(private CacheItemPoolInterface $cache) {}', StoreFinder::CACHE];
        yield 'the cache of Symfony' => ['function __construct(private ?CacheInterface $cache = null) {}', StoreFinder::CACHE];
        yield 'Redis' => ['function __construct(private readonly RedisService $redis) {}', StoreFinder::CACHE];
        yield 'Redis or nothing' => ['function __construct(private RedisService|null $redis) {}', StoreFinder::CACHE];
        yield 'a client of its own' => ['function __construct(private \Predis\Client $redis) {}', StoreFinder::CACHE];
        yield 'a function of PHP' => ['function a() { file_put_contents($path, $text); }', StoreFinder::FILE];
        yield 'a function of PHP from the root' => ['function a() { return @\copy($from, $to); }', StoreFinder::FILE];
        yield 'an open file' => ["function a() { \$file = fopen(\$path, 'wb'); }", StoreFinder::FILE];
        yield 'a picture' => ['function a() { imagepng($image, $path); }', StoreFinder::FILE];
        yield 'a picture of Imagick' => ['function a() { $image->writeImage($path); }', StoreFinder::FILE];
        yield 'the filesystem of Symfony' => ['function a() { $this->filesystem->dumpFile($path, $wav); }', StoreFinder::FILE];
        yield 'an upload' => ['function a() { $uploadedFile->move($folder, $name); }', StoreFinder::FILE];
        yield 'a document' => ["function a() { IOFactory::createWriter(\$word, 'Word2007')->save(\$path); }", StoreFinder::FILE];
        yield 'a filled template' => ['function a() { $template->saveAs($path); }', StoreFinder::FILE];
        yield 'an archive' => ['function a() { $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE); }', StoreFinder::FILE];
        yield 'the helper' => ['function a() { FileHelper::writeFile($path, $text); }', StoreFinder::FILE];
        yield 'a folder another program writes to' => ['function a() { FileHelper::ensureParentDirectory($path); }', StoreFinder::FILE];
        yield 'a collection' => ["function a() { \$this->http->request('PUT', \$url.'/collections/drafts/points'); }", StoreFinder::COLLECTION];
    }

    public function testANewCollectionTurnsTheListRed(): void
    {
        $new = ['Service/Foo/Drafts' => "<?php final class Drafts { private const DEFAULT_DRAFTS_COLLECTION = 'user_drafts'; }"];

        self::assertSame(['user_drafts'], self::unlistedCollections($new));
    }

    #[DataProvider('otherCode')]
    public function testWhatStoresNothingIsLeftAlone(string $body): void
    {
        self::assertSame([], StoreFinder::ways('<?php final class Reader { '.$body.' }'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherCode(): iterable
    {
        yield 'reads a file' => ["function a() { \$file = fopen(\$path, 'rb'); return file_get_contents(\$path); }"];
        yield 'reads an archive' => ['function a() { $zip->open($path, \ZipArchive::RDONLY); }'];
        yield 'memory' => ["function a() { return fopen('php://temp', 'w+'); }"];
        yield 'sends a picture' => ['function a() { imagepng($image); }'];
        yield 'methods with the same names' => ['function copy() {} function rename() { $this->rows->copy($a); $this->members->move($chat, null); }'];
        yield 'a comment' => ['/** @see file_put_contents() */ // copy($a, $b)'."\n"];
    }

    /**
     * @param array<string, string> $sources
     *
     * @return list<string> class and what it does
     */
    private static function unlisted(array $sources): array
    {
        $listed = array_flip(ChatStores::listed());
        $unlisted = [];
        foreach ($sources as $class => $source) {
            $ways = isset($listed[$class]) ? [] : StoreFinder::ways($source);
            if ([] !== $ways) {
                $unlisted[] = $class.' '.implode(', ', $ways);
            }
        }

        return $unlisted;
    }

    /**
     * @param array<string, string> $sources
     *
     * @return list<string>
     */
    private static function unlistedCollections(array $sources): array
    {
        $collections = array_merge(...array_values(array_map(StoreFinder::collections(...), $sources)));

        return array_values(array_diff($collections, array_keys(ChatStores::COLLECTIONS)));
    }

    /**
     * @return array<string, string> the code of the application and of the plugins, by the path the lists use
     */
    private static function sources(): array
    {
        if (null !== self::$sources) {
            return self::$sources;
        }
        $sources = [];
        $backend = \dirname(__DIR__, 2);
        foreach ([$backend.'/src' => '', $backend.'/../plugins' => 'plugins', '/plugins' => 'plugins'] as $root => $name) {
            if (!is_dir($root)) {
                continue;
            }
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $class = ltrim($name.substr($file->getPathname(), \strlen($root), -4), '/');
                if ('php' === $file->getExtension() && 1 !== preg_match(self::LOCAL_PLUGINS, $class)) {
                    $sources[$class] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        ksort($sources);

        return self::$sources = $sources;
    }
}
