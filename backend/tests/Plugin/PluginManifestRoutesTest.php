<?php

declare(strict_types=1);

namespace App\Tests\Plugin;

use App\Service\Plugin\PluginManifest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Every shipped manifest loads, and its routes[] are exactly the routes the
 * plugin's controllers declare. A path in routes[] is absolute (/api/...) or
 * relative to /api/v1/user/{userId}/plugins/<name>. Nothing compared the two
 * before; synascriber's list was wrong for three routes until #2642.
 */
final class PluginManifestRoutesTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function plugins(): iterable
    {
        foreach (array_keys(PluginTree::plugins()) as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('plugins')]
    public function testTheManifestLoadsUnderItsFolderName(string $name): void
    {
        $manifest = PluginManifest::fromArray(PluginTree::plugins()[$name]['manifest']);

        self::assertSame(
            $name,
            $manifest->name,
            sprintf('plugins/%s/manifest.json is named "%s"; installing a plugin looks its folder up by that name', $name, $manifest->name),
        );
    }

    #[DataProvider('plugins')]
    public function testTheManifestListsTheRoutesItsControllersDeclare(string $name): void
    {
        $plugin = PluginTree::plugins()[$name];
        $declared = $this->declaredRoutes($plugin['namespace']);
        $listed = $this->listedRoutes($name, $plugin['manifest']);

        self::assertSame(
            ['declared, not listed' => [], 'listed, not declared' => []],
            [
                'declared, not listed' => array_values(array_diff($declared, $listed)),
                'listed, not declared' => array_values(array_diff($listed, $declared)),
            ],
            sprintf('plugins/%s/manifest.json routes[] and the routes of %s differ', $name, $plugin['namespace']),
        );
    }

    /**
     * @return list<string> "METHOD /path" for every route whose controller is in the namespace
     */
    private function declaredRoutes(string $namespace): array
    {
        self::bootKernel();
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        $routes = [];
        foreach ($router->getRouteCollection() as $route) {
            $controller = $route->getDefault('_controller');
            if (!\is_string($controller) || !str_starts_with($controller, $namespace.'\\')) {
                continue;
            }
            foreach ($route->getMethods() ?: ['ANY'] as $method) {
                $routes[] = $method.' '.$route->getPath();
            }
        }
        sort($routes);

        return $routes;
    }

    /**
     * @param array<string, mixed> $manifest
     *
     * @return list<string> "METHOD /path" for every entry of routes[]
     */
    private function listedRoutes(string $name, array $manifest): array
    {
        $entries = $manifest['routes'] ?? [];
        self::assertIsArray($entries, sprintf('plugins/%s/manifest.json: routes must be a list', $name));

        $routes = [];
        foreach ($entries as $index => $entry) {
            $path = \is_array($entry) ? (string) ($entry['path'] ?? '') : '';
            $method = \is_array($entry) ? strtoupper((string) ($entry['method'] ?? '')) : '';
            self::assertTrue(
                '' !== $path && '' !== $method,
                sprintf('plugins/%s/manifest.json: routes[%s] needs a path and a method', $name, (string) $index),
            );
            $routes[] = $method.' '.(str_starts_with($path, '/api/') ? $path : '/api/v1/user/{userId}/plugins/'.$name.$path);
        }
        sort($routes);

        return $routes;
    }
}
