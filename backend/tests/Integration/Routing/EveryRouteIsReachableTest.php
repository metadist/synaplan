<?php

declare(strict_types=1);

namespace App\Tests\Integration\Routing;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Every route answers its own address. A route whose path an earlier route
 * also matches never runs: `GET /api/v1/chats/export-all` was answered by
 * `GET /api/v1/chats/{id}` until that id was limited to digits.
 *
 * Path variables are filled with the first sample their requirement accepts,
 * so a route with a constrained id is not mistaken for its static sibling.
 */
final class EveryRouteIsReachableTest extends KernelTestCase
{
    private const SAMPLES = ['x', '1', 'en', 'index', 'jsonld', 'pi_a1', 'mcp', 'a/b', '00000000-0000-4000-8000-000000000001', 'aaaaaaaaaaaaaaaa', 'aaaaaaaaaaaaaaaaaaaaaa', '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', '7K3MPQ9XWR2T', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', ''];

    /** Routes another route answers by design. */
    private const ANSWERED_ELSEWHERE = [
        'api_plugin_synaform_assets' => 'app_plugin_asset serves the frontend files of every installed plugin under the same address.',
    ];

    private const MIN_CHECKED_ROUTES = 500;

    /** API Platform's own error resources: one route per output format, picked by content negotiation. */
    private const API_PLATFORM_PREFIX = '_api_';

    public function testEveryRouteIsMatchedByItsOwnPath(): void
    {
        $routes = $this->routes();

        $shadowed = [];
        $checked = 0;
        foreach ($routes as $name => $route) {
            if (isset(self::ANSWERED_ELSEWHERE[$name]) || str_starts_with($name, self::API_PLATFORM_PREFIX) || '' !== $route->getHost() || '' !== $route->getCondition()) {
                continue;
            }
            ++$checked;
            $path = self::pathFor($route);
            if (null === $path) {
                $shadowed[] = sprintf('%s %s: no sample in SAMPLES satisfies its requirements', $name, $route->getPath());
                continue;
            }
            foreach ($route->getMethods() ?: ['GET'] as $method) {
                $match = self::match($routes, $method, $path);
                if ($match !== $name) {
                    $shadowed[] = sprintf('%s %s (%s) is answered by %s', $method, $path, $name, $match);
                }
            }
        }

        self::assertGreaterThan(self::MIN_CHECKED_ROUTES, $checked);
        self::assertSame([], $shadowed, "Routes another route answers first (constrain the earlier route's variables):\n".implode("\n", $shadowed));
    }

    public function testEveryExemptionStillNamesARouteThatIsAnsweredElsewhere(): void
    {
        $routes = $this->routes();

        foreach (array_keys(self::ANSWERED_ELSEWHERE) as $name) {
            $route = $routes->get($name);
            self::assertNotNull($route, $name.' no longer exists; drop its exemption.');
            $path = self::pathFor($route);
            self::assertNotNull($path);
            self::assertNotSame($name, self::match($routes, ($route->getMethods() ?: ['GET'])[0], $path), $name.' is reachable again; drop its exemption.');
        }
    }

    private function routes(): RouteCollection
    {
        self::bootKernel();

        return static::getContainer()->get('router')->getRouteCollection();
    }

    private static function match(RouteCollection $routes, string $method, string $path): string
    {
        try {
            return (string) ((new UrlMatcher($routes, (new RequestContext())->setMethod($method)))->match($path)['_route'] ?? '');
        } catch (ExceptionInterface $e) {
            return $e::class;
        }
    }

    private static function pathFor(Route $route): ?string
    {
        $path = $route->getPath();
        foreach ($route->compile()->getPathVariables() as $variable) {
            $requirement = $route->getRequirement($variable);
            $sample = null === $requirement
                ? self::SAMPLES[0]
                : array_values(array_filter(self::SAMPLES, static fn (string $candidate): bool => 1 === preg_match('#^(?:'.$requirement.')$#', $candidate)))[0] ?? null;
            if (null === $sample) {
                return null;
            }
            $path = str_replace('{'.$variable.'}', $sample, $path);
        }

        return $path;
    }
}
