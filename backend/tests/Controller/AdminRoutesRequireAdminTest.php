<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Module\Http\ModuleGateListener;
use App\Tests\Support\RouteAccessProbe;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Every administrator route refuses everyone else.
 *
 * The routes are read from the router, so a new admin endpoint is covered the
 * moment it exists. An admin route is any route with an `admin` path segment
 * or an `*Admin*` controller class, plus the admin-only routes listed in
 * ADMIN_ONLY_ELSEWHERE (a route behind #[IsGranted('ROLE_ADMIN')] elsewhere
 * must be listed there); there is no firewall rule for them, each
 * controller checks the role itself.
 */
final class AdminRoutesRequireAdminTest extends WebTestCase implements RouteAccessProbe
{
    use AuthenticatedTestTrait;

    /**
     * Routes that match the admin selection but are reachable without the
     * administrator role by design.
     */
    private const NOT_ADMIN_ONLY = [
        'api_setup_admin' => 'First-run setup creates the first administrator; public until any account exists, 409 afterwards.',
    ];

    /**
     * Admin-only routes outside `/admin` and `*Admin*` controllers. Listed by
     * name, so a route whose role check is dropped stays in the test and fails
     * there instead of silently leaving the selection. A route behind
     * #[IsGranted('ROLE_ADMIN')] is caught when it is missing here; a route
     * that checks the role inside the action must be added by hand.
     */
    private const ADMIN_ONLY_ELSEWHERE = [
        'api_setup_complete',
        'api_config_features_status',
        'api_config_routing_summary_model_get',
        'api_config_routing_summary_model_save',
        'api_messages_gateway_put_upstream',
        'api_messages_gateway_put_aliases',
        'api_messages_gateway_put_flags',
    ];

    private const MIN_ADMIN_ROUTES = 120;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
    }

    public function testEveryAdminRouteRefusesASignedInNonAdmin(): void
    {
        $member = $this->createMember();
        $this->authenticateClient($this->client, $member);

        $failures = $this->requestAll(
            (string) $member->getId(),
            static fn (Response $response): bool => Response::HTTP_FORBIDDEN === $response->getStatusCode() || self::isModuleGate($response),
        );

        self::assertSame([], $failures, "Admin routes that did not refuse a signed-in non-admin with 403 (add #[IsGranted('ROLE_ADMIN')] to the controller, so the role is checked before any lookup):\n".implode("\n", $failures));
    }

    public function testEveryAdminRouteRefusesAnAnonymousRequest(): void
    {
        $failures = $this->requestAll(
            '1',
            static fn (Response $response): bool => Response::HTTP_UNAUTHORIZED === $response->getStatusCode(),
        );

        self::assertSame([], $failures, "Admin routes that did not answer 401 without sign-in:\n".implode("\n", $failures));
    }

    public function testEveryExemptionStillNamesARealRoute(): void
    {
        $names = array_keys(iterator_to_array(static::getContainer()->get('router')->getRouteCollection()));

        self::assertSame([], array_values(array_diff(array_keys(self::NOT_ADMIN_ONLY), $names)));
        self::assertSame([], array_values(array_diff(self::ADMIN_ONLY_ELSEWHERE, $names)), 'ADMIN_ONLY_ELSEWHERE names a route that does not exist.');
    }

    public function testEveryRouteBehindTheAdminRoleIsInTheSelection(): void
    {
        $unlisted = [];
        foreach (static::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            if (self::requiresAdminRole((string) $route->getDefault('_controller')) && !self::isAdminByLocation($route) && !\in_array($name, self::ADMIN_ONLY_ELSEWHERE, true)) {
                $unlisted[] = $name;
            }
        }

        self::assertSame([], $unlisted, "Routes behind #[IsGranted('ROLE_ADMIN')] outside /admin. Add them to AdminRoutesRequireAdminTest::ADMIN_ONLY_ELSEWHERE so they stay checked if the attribute is ever dropped:\n  ".implode("\n  ", $unlisted));
    }

    /**
     * A 404 refuses only when the module gate answered it. Any other 404 can
     * come from a lookup of the filled-in id, which tells nothing about the
     * role check.
     */
    private static function isModuleGate(Response $response): bool
    {
        if (Response::HTTP_NOT_FOUND !== $response->getStatusCode()) {
            return false;
        }
        $body = json_decode((string) $response->getContent(), true);

        return \is_array($body) && ModuleGateListener::ERROR_CODE === ($body['error'] ?? null);
    }

    /**
     * @param callable(Response): bool $refused
     *
     * @return list<string>
     */
    private function requestAll(string $idValue, callable $refused): array
    {
        $routes = $this->adminRoutes();
        self::assertGreaterThanOrEqual(self::MIN_ADMIN_ROUTES, \count($routes), 'The admin route selection matched suspiciously few routes.');

        $failures = [];
        foreach ($routes as $name => $route) {
            $uri = $this->uriFor($route, $idValue);
            foreach ($route->getMethods() ?: ['GET'] as $method) {
                $this->client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
                $response = $this->client->getResponse();
                if (!$refused($response)) {
                    $failures[] = sprintf('%s %s (%s) answered %d', $method, $uri, $name, $response->getStatusCode());
                }
            }
        }

        return $failures;
    }

    public static function probedRoutes(RouteCollection $routes): array
    {
        return array_keys(self::selectAdminRoutes($routes));
    }

    /**
     * @return array<string, Route>
     */
    private function adminRoutes(): array
    {
        return self::selectAdminRoutes(static::getContainer()->get('router')->getRouteCollection());
    }

    /**
     * @return array<string, Route>
     */
    private static function selectAdminRoutes(RouteCollection $collection): array
    {
        $routes = [];
        foreach ($collection as $name => $route) {
            if (isset(self::NOT_ADMIN_ONLY[$name])) {
                continue;
            }
            if (self::isAdminByLocation($route) || \in_array($name, self::ADMIN_ONLY_ELSEWHERE, true)) {
                $routes[$name] = $route;
            }
        }

        return $routes;
    }

    private static function isAdminByLocation(Route $route): bool
    {
        $controller = (string) $route->getDefault('_controller');
        $class = substr(strrchr('\\'.strstr($controller.'::', '::', true), '\\') ?: '', 1);

        return 1 === preg_match('#/admin(/|$)#', $route->getPath()) || str_contains($class, 'Admin');
    }

    /**
     * A controller or action that declares #[IsGranted('ROLE_ADMIN')].
     */
    private static function requiresAdminRole(string $controller): bool
    {
        [$class, $method] = array_pad(explode('::', $controller, 2), 2, '__invoke');
        if (!class_exists($class)) {
            return false;
        }
        $reflection = new \ReflectionClass($class);
        $attributes = $reflection->getAttributes(IsGranted::class);
        if ($reflection->hasMethod($method)) {
            $attributes = array_merge($attributes, $reflection->getMethod($method)->getAttributes(IsGranted::class));
        }
        foreach ($attributes as $attribute) {
            if ('ROLE_ADMIN' === ($attribute->getArguments()[0] ?? $attribute->getArguments()['attribute'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fills path variables so an unguarded handler would act on a real
     * account (the caller's own) instead of failing on a missing record.
     */
    private function uriFor(Route $route, string $idValue): string
    {
        return (string) preg_replace_callback(
            '/\{(\w+)\}/',
            static fn (array $m): string => preg_match('/id$/i', $m[1]) || str_contains((string) $route->getRequirement($m[1]), '\d') ? $idValue : 'x',
            $route->getPath(),
        );
    }

    private function createMember(): User
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $member = (new User())
            ->setMail('admin-guard-'.uniqid().'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('admin-guard-'.uniqid())
            ->setUserLevel('PRO');
        $member->setCreated(date('YmdHis'));
        $member->setEmailVerified(true);
        $em->persist($member);
        $em->flush();

        return $member;
    }
}
