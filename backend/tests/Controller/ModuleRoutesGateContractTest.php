<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\Config;
use App\Entity\User;
use App\Module\Contract\FeatureModuleInterface;
use App\Module\Gate\ModuleGateConfig;
use App\Module\Http\ModuleGateListener;
use App\Module\ModuleRegistry;
use App\Tests\Trait\AuthenticatedTestTrait;
use App\Tests\Unit\Module\Fixture\BuildsAllModules;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;

/**
 * An operator who turns a module's gate on while the module is not set up
 * removes the feature from the API: every route the module claims answers
 * `404 feature_not_configured` through the real router, firewall and kernel.
 *
 * Route ownership is each module's own `routeNames()`, so a new route under a
 * listed prefix is covered the moment it exists, and an entry that no longer
 * names a route fails here instead of leaving the feature silently ungated.
 */
final class ModuleRoutesGateContractTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use BuildsAllModules;

    /** Path values tried in order until one satisfies the route's requirement. */
    private const PATH_VALUES = ['1', 'x', 'en', '00000000-0000-4000-8000-000000000001'];

    private const MIN_GATED_ROUTES = 80;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
    }

    public function testTheKernelLoadsExactlyTheModulesThisTestGates(): void
    {
        $fixtureIds = array_keys($this->allModules());
        sort($fixtureIds);

        self::assertSame($fixtureIds, static::getContainer()->get(ModuleRegistry::class)->ids());
    }

    public function testEveryRouteNameAModuleClaimsIsARealRoute(): void
    {
        $names = array_keys(static::getContainer()->get('router')->getRouteCollection()->all());

        $missing = [];
        foreach (static::getContainer()->get(ModuleRegistry::class)->all() as $id => $module) {
            foreach ($module->routeNames() as $pattern) {
                $exists = str_ends_with($pattern, '*')
                    ? [] !== array_filter($names, static fn (string $name): bool => str_starts_with($name, substr($pattern, 0, -1)))
                    : \in_array($pattern, $names, true);
                if (!$exists) {
                    $missing[] = $id.': '.$pattern;
                }
            }
        }

        self::assertSame([], $missing, "Module route entries that name no route (a renamed route is no longer gated; update routeNames()):\n".implode("\n", $missing));
    }

    public function testEveryClaimedRouteAnswersFeatureNotConfiguredWhileItsModuleIsAbsentAndGated(): void
    {
        $this->client->disableReboot();
        $admin = $this->createAdmin();
        $this->authenticateClient($this->client, $admin);
        $apiKey = $this->createApiKey($admin);
        $modules = $this->gateEveryAbsentModule();

        $routes = [];
        foreach (static::getContainer()->get('router')->getRouteCollection()->all() as $name => $route) {
            $owner = $modules->forRoute($name);
            if (null !== $owner) {
                $routes[$name] = [$route, $owner];
            }
        }
        self::assertGreaterThanOrEqual(self::MIN_GATED_ROUTES, \count($routes), 'The modules claim suspiciously few routes.');

        $failures = [];
        foreach ($routes as $name => [$route, $owner]) {
            $uri = self::uriFor($route);
            if (null === $uri) {
                $failures[] = sprintf('%s (%s): no value in PATH_VALUES satisfies its path requirements', $name, $owner->id());
                continue;
            }
            $server = ['CONTENT_TYPE' => 'application/json'];
            if (str_starts_with($uri, '/v1/')) {
                $server['HTTP_X_API_KEY'] = $apiKey;
            }
            foreach ($route->getMethods() ?: ['GET'] as $method) {
                $this->client->request($method, $uri, [], [], $server, '{}');
                $response = $this->client->getResponse();
                if (!self::isGateAnswerFor($response, $owner)) {
                    $failures[] = sprintf('%s %s (%s, module %s) answered %d %s', $method, $uri, $name, $owner->id(), $response->getStatusCode(), substr((string) $response->getContent(), 0, 120));
                }
            }
        }

        self::assertSame([], $failures, "Routes of an absent, gated module that still reached something other than the gate:\n".implode("\n", $failures));
    }

    /** The web app hides a module's surfaces from this block, see `useModuleFeature.ts`. */
    public function testRuntimeConfigReportsEveryAbsentModuleAsNotConfiguredAndGated(): void
    {
        $this->client->disableReboot();
        $this->authenticateClient($this->client, $this->createAdmin());
        $modules = $this->gateEveryAbsentModule();

        $this->client->request('GET', '/api/v1/config/runtime');
        self::assertResponseIsSuccessful();
        $states = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['modules'] ?? null;

        $expected = array_fill_keys($modules->ids(), ['configured' => false, 'gated' => true]);
        self::assertSame($expected, $states);
    }

    /**
     * Every module is absent (built without configuration) and its gate row is
     * on, as an operator would leave it under System configuration → Features.
     */
    private function gateEveryAbsentModule(): ModuleRegistry
    {
        $factories = [];
        foreach ($this->allModules() as $id => $module) {
            self::assertFalse($module->isConfigured(), $id.' must be absent for this test');
            $factories[$id] = static fn (): FeatureModuleInterface => $module;
        }
        $registry = new ModuleRegistry(new ServiceLocator($factories));
        static::getContainer()->set(ModuleRegistry::class, $registry);

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        foreach ($registry->ids() as $id) {
            $setting = ModuleGateConfig::settingFor($id);
            $row = $em->getRepository(Config::class)->findOneBy(['ownerId' => 0, 'group' => ModuleGateConfig::GROUP, 'setting' => $setting]);
            if (!$row instanceof Config) {
                $row = (new Config())->setOwnerId(0)->setGroup(ModuleGateConfig::GROUP)->setSetting($setting);
                $em->persist($row);
            }
            $row->setValue('1');
        }
        $em->flush();
        static::getContainer()->get(ModuleGateConfig::class)->reset();

        return $registry;
    }

    private static function isGateAnswerFor(Response $response, FeatureModuleInterface $owner): bool
    {
        if (Response::HTTP_NOT_FOUND !== $response->getStatusCode()) {
            return false;
        }
        $body = json_decode((string) $response->getContent(), true);

        return \is_array($body)
            && ModuleGateListener::ERROR_CODE === ($body['error'] ?? null)
            && $owner->id() === ($body['module'] ?? null);
    }

    private static function uriFor(Route $route): ?string
    {
        $uri = $route->getPath();
        foreach ($route->compile()->getPathVariables() as $variable) {
            $requirement = $route->getRequirement($variable);
            $value = null === $requirement
                ? self::PATH_VALUES[0]
                : array_values(array_filter(self::PATH_VALUES, static fn (string $candidate): bool => 1 === preg_match('#^(?:'.$requirement.')$#', $candidate)))[0] ?? null;
            if (null === $value) {
                return null;
            }
            $uri = str_replace('{'.$variable.'}', $value, $uri);
        }

        return $uri;
    }

    private function createAdmin(): User
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $admin = (new User())
            ->setMail('module-gate-'.uniqid().'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('module-gate-'.uniqid())
            ->setUserLevel('ADMIN');
        $admin->setCreated(date('YmdHis'));
        $admin->setEmailVerified(true);
        $em->persist($admin);
        $em->flush();

        return $admin;
    }

    /** The `/v1` firewall takes API keys only, not the session cookie. */
    private function createApiKey(User $owner): string
    {
        $plain = 'sk_'.bin2hex(random_bytes(16));
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->persist((new ApiKey())->setOwner($owner)->setKey($plain)->setStatus('active')->setName('Module gate contract')->setScopes(['*']));
        $em->flush();

        return $plain;
    }
}
