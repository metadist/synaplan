<?php

declare(strict_types=1);

namespace App\Tests\Plugin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A plugin that ships PHP in the image has tests of its own in
 * backend/tests/Plugin/<Namespace>/, where PHPUnit, PHPStan and php-cs-fixer
 * already read. plugins/<id>/backend/tests/ holds fixtures only.
 */
final class BundledPluginsAreTestedTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pluginsWithABackend(): iterable
    {
        foreach (PluginTree::plugins() as $name => $plugin) {
            if (is_dir($plugin['dir'].'/backend')) {
                yield $name => [$name, $plugin['namespace']];
            }
        }
    }

    #[DataProvider('pluginsWithABackend')]
    public function testThePluginHasATestOfItsOwn(string $name, string $namespace): void
    {
        $folder = substr($namespace, (int) strrpos($namespace, '\\') + 1);

        self::assertNotSame(
            [],
            $this->testFiles(__DIR__.'/'.$folder),
            sprintf('plugins/%s ships PHP, but backend/tests/Plugin/%s/ holds no *Test.php', $name, $folder),
        );
    }

    /**
     * @return list<string>
     */
    private function testFiles(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), 'Test.php')) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
