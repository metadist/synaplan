<?php

declare(strict_types=1);

namespace App\Tests\Plugin;

/**
 * The plugins this build ships, read from the directory the kernel and
 * tests/bootstrap.php load them from: PLUGINS_DIR, then /plugins (the
 * containers and CI), then the checkout.
 */
final class PluginTree
{
    public static function directory(): string
    {
        foreach (array_filter([getenv('PLUGINS_DIR') ?: null, '/plugins', \dirname(__DIR__, 3).'/plugins']) as $dir) {
            if ([] !== (glob($dir.'/*/manifest.json') ?: [])) {
                return $dir;
            }
        }

        throw new \RuntimeException('No plugins directory with a manifest.json was found.');
    }

    /**
     * @return array<string, array{dir: string, manifest: array<string, mixed>, namespace: string}> keyed by folder name
     */
    public static function plugins(): array
    {
        $plugins = [];
        foreach (glob(self::directory().'/*/manifest.json') ?: [] as $path) {
            $dir = \dirname($path);
            $manifest = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
            if (!\is_array($manifest)) {
                throw new \RuntimeException($path.' is not a JSON object.');
            }

            $namespace = $manifest['namespace'] ?? null;
            if (!\is_string($namespace) || '' === trim($namespace)) {
                $namespace = 'Plugin\\'.ucfirst((string) ($manifest['id'] ?? basename($dir)));
            }

            $plugins[basename($dir)] = ['dir' => $dir, 'manifest' => $manifest, 'namespace' => rtrim($namespace, '\\')];
        }
        ksort($plugins);

        return $plugins;
    }
}
