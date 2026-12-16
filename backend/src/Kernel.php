<?php

namespace App;

use App\AI\Catalog\Attribute\AsAiProvider;
use App\AI\Catalog\DependencyInjection\ProviderCatalogPass;
use App\AI\Pipeline\AsAiCallHook;
use App\DependencyInjection\Compiler\EnableTestSavepointsPass;
use App\DependencyInjection\Compiler\PerfTestProviderPass;
use App\Module\Contract\FeatureModuleInterface;
use App\Module\DependencyInjection\FeatureModuleTagPass;
use App\Plug\DependencyInjection\PlugDeclarationCheckPass;
use App\Plug\Extraction\ContentExtractorInterface;
use App\Plug\Rerank\RerankProviderInterface;
use App\Plug\WebSearch\WebSearchProviderInterface;
use App\Security\AppSecretGuard;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\JsonSchemaConfigDumpPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\PhpConfigReferenceDumpPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /** @var list<array{dir: string, namespace: string}>|null */
    private ?array $discoveredPlugins = null;

    public function boot(): void
    {
        // A warm cache skips configureContainer(), the only other caller, and
        // the dumped container loads just its own service classes. Without this
        // every other plugin class (value objects, static factories) is unknown.
        $this->getPlugins();

        parent::boot();

        if ('prod' === $this->environment) {
            $secret = $this->getContainer()->getParameter('kernel.secret');
            AppSecretGuard::assertUsable(\is_string($secret) ? $secret : '');
        }
    }

    public function shutdown(): void
    {
        // Symfony 8.2 releases every service on shutdown. The test client shuts
        // the kernel down between requests, and the test still holds the entity
        // manager from the first boot. Releasing the services replaces that
        // manager, so entities loaded for cleanup are detached and a new
        // connection cannot see the test transaction. Shut down like 8.1: stop
        // the bundles, and leave the services in place.
        if ('test' !== $this->environment || !$this->booted) {
            parent::shutdown();

            return;
        }

        $this->booted = false;

        foreach ($this->bundles as $bundle) {
            $bundle->shutdown();
            $bundle->setContainer(null);
        }

        $this->container = null;
        $this->releaseRequestState();
    }

    /**
     * Kernel::shutdown() clears these. They are private on the parent, and the
     * test shutdown above does not call it.
     */
    private function releaseRequestState(): void
    {
        $kernel = new \ReflectionClass(BaseKernel::class);
        $kernel->getProperty('requestStackSize')->setValue($this, 0);
        $kernel->getProperty('resetServices')->setValue($this, false);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        // Absolute config dir (not '../config') so a test kernel subclass living
        // in another directory still imports backend/config — __DIR__ here is
        // always backend/src regardless of the runtime subclass.
        $configDir = \dirname(__DIR__).'/config';
        $container->import($configDir.'/{packages}/*.yaml');
        $container->import($configDir.'/{packages}/'.$this->environment.'/*.yaml');

        if (is_file($configDir.'/services.yaml')) {
            $container->import($configDir.'/services.yaml');
            $container->import($configDir.'/{services}_'.$this->environment.'.yaml');
        } elseif (is_file($path = $configDir.'/services.php')) {
            (require $path)($container->withPath($path), $this);
        }

        if ('test' === $this->environment
            && class_exists(\DAMA\DoctrineTestBundle\DAMADoctrineTestBundle::class)
        ) {
            $container->extension('dama_doctrine_test', [
                'enable_static_connection' => true,
                'enable_static_meta_data_cache' => true,
                'enable_static_query_cache' => true,
            ]);
        }

        $this->loadPluginServices($container);

        // Keys a plugin declared in provides.plugs, so PlugKeyStore lets a
        // plugin adapter store and read its secret. Always set (default []) so
        // services.yaml can bind %plug.plugin_keys% unconditionally.
        $container->parameters()->set('plug.plugin_keys', $this->collectPluginPlugKeys());
    }

    /**
     * @return list<string>
     */
    private function collectPluginPlugKeys(): array
    {
        $keys = [];
        foreach ($this->getPlugins() as $plugin) {
            $manifestPath = $plugin['dir'].'/manifest.json';
            $raw = is_file($manifestPath) ? file_get_contents($manifestPath) : false;
            $data = false === $raw ? null : json_decode($raw, true);
            if (!is_array($data)) {
                continue;
            }
            $plugs = $data['provides']['plugs'] ?? null;
            if (!is_array($plugs)) {
                continue;
            }
            foreach ($plugs as $plug) {
                if (is_array($plug) && is_string($plug['key'] ?? null) && '' !== $plug['key']) {
                    $keys[strtolower($plug['key'])] = true;
                }
            }
        }

        return array_keys($keys);
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Tag plug adapters container-wide so plugin-provided adapters (loaded
        // via the fluent API, outside services.yaml's _instanceof scope) reach
        // their registry exactly like the core adapters do.
        $container->registerForAutoconfiguration(ContentExtractorInterface::class)->addTag('app.plug.extractor');
        $container->registerForAutoconfiguration(WebSearchProviderInterface::class)->addTag('app.plug.web_search');
        $container->registerForAutoconfiguration(RerankProviderInterface::class)->addTag('app.plug.rerank');
        $container->registerAttributeForAutoconfiguration(
            AsAiCallHook::class,
            static function (ChildDefinition $definition, AsAiCallHook $attribute): void {
                $definition->addTag('app.ai.call_hook', ['priority' => $attribute->priority]);
            },
        );

        // Feature modules: every descriptor reaches ModuleRegistry by implementing
        // the interface; the pass indexes the tag by the class's ID constant and
        // refuses duplicate ids at compile time.
        $container->registerForAutoconfiguration(FeatureModuleInterface::class)->addTag(FeatureModuleTagPass::TAG);
        $container->addCompilerPass(new FeatureModuleTagPass());

        // AI providers: every class with #[AsAiProvider] describes itself and
        // reaches ProviderCatalog by class name, without being instantiated.
        $container->registerAttributeForAutoconfiguration(AsAiProvider::class, ProviderCatalogPass::configure(...));
        $container->addCompilerPass(new ProviderCatalogPass());
        $container->addCompilerPass(new PerfTestProviderPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 100);

        // Nested-transaction savepoints are required by dama/doctrine-test-bundle
        // on MariaDB/MySQL. We register the compiler pass conditionally because
        // the doctrine-bundle YAML key `use_savepoints` is only available with
        // DBAL 4.x, and we currently ship against DBAL 3.x. See the pass's
        // class docblock for the full rationale.
        if ('test' === $this->environment) {
            $container->addCompilerPass(new EnableTestSavepointsPass());
        }

        // A plugin class that implements a plug interface is tagged app.plug.*
        // by autoconfiguration; this pass refuses one the manifest did not
        // declare in provides.plugs, so contributing an adapter is explicit.
        $container->addCompilerPass(new PlugDeclarationCheckPass($this->getPlugins()));

        // A debug compile would rewrite config/schema.json and
        // config/reference.php. The dump this Symfony writes drops forms the
        // framework still accepts, and it leaves the checkout dirty. The
        // committed files stay.
        $passes = $container->getCompilerPassConfig();
        $passes->setBeforeOptimizationPasses(array_values(array_filter(
            $passes->getBeforeOptimizationPasses(),
            static fn (CompilerPassInterface $pass): bool => !$pass instanceof PhpConfigReferenceDumpPass
                && !$pass instanceof JsonSchemaConfigDumpPass,
        )));
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $configDir = \dirname(__DIR__).'/config';
        $routes->import($configDir.'/{routes}/'.$this->environment.'/*.yaml');
        $routes->import($configDir.'/{routes}/*.yaml');

        if (is_file($configDir.'/routes.yaml')) {
            $routes->import($configDir.'/routes.yaml');
        } elseif (is_file($path = $configDir.'/routes.php')) {
            (require $path)($routes->withPath($path), $this);
        }

        $this->loadPluginRoutes($routes);
    }

    private function loadPluginServices(ContainerConfigurator $container): void
    {
        $plugins = $this->getPlugins();
        if ([] === $plugins) {
            return;
        }

        $services = $container->services();
        $services->defaults()
            ->autowire()
            ->autoconfigure();

        foreach ($plugins as $plugin) {
            $services
                ->load($plugin['namespace'].'\\', $plugin['dir'].'/backend/')
                ->exclude($plugin['dir'].'/backend/{Entity,migrations,tests}');
        }
    }

    private function loadPluginRoutes(RoutingConfigurator $routes): void
    {
        foreach ($this->getPlugins() as $plugin) {
            $controllerDir = $plugin['dir'].'/backend/Controller';
            if (is_dir($controllerDir)) {
                $routes->import($controllerDir, 'attribute');
            }
        }
    }

    /**
     * Discovers plugins and registers their autoload paths (once).
     *
     * @return list<array{dir: string, namespace: string}>
     */
    private function getPlugins(): array
    {
        if (null !== $this->discoveredPlugins) {
            return $this->discoveredPlugins;
        }

        $pluginsDir = $this->resolvePluginsDir();
        if (null === $pluginsDir) {
            return $this->discoveredPlugins = [];
        }

        $manifests = glob($pluginsDir.'/*/manifest.json');
        if (!$manifests) {
            return $this->discoveredPlugins = [];
        }

        $plugins = [];
        foreach ($manifests as $manifestPath) {
            $pluginDir = \dirname($manifestPath);
            if (!is_dir($pluginDir.'/backend')) {
                continue;
            }

            $data = json_decode(file_get_contents($manifestPath), true);
            if (!$data) {
                continue;
            }

            $namespace = $data['namespace'] ?? null;
            if (null === $namespace) {
                $id = $data['id'] ?? basename($pluginDir);
                if (!preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
                    continue;
                }
                $namespace = 'Plugin\\'.ucfirst($id);
            }

            $plugins[] = ['dir' => $pluginDir, 'namespace' => $namespace];
        }

        $this->discoveredPlugins = $plugins;

        if ([] !== $plugins) {
            $loader = require $this->getProjectDir().'/vendor/autoload.php';
            foreach ($plugins as $plugin) {
                $loader->addPsr4($plugin['namespace'].'\\', $plugin['dir'].'/backend/');
            }
        }

        return $plugins;
    }

    private function resolvePluginsDir(): ?string
    {
        // Test-only override so a suite can boot against a fixture plugin
        // directory without touching the real /plugins mount.
        $override = getenv('PLUGINS_DIR');
        if (is_string($override) && '' !== $override && is_dir($override)) {
            return $override;
        }

        if (is_dir('/plugins')) {
            return '/plugins';
        }

        $local = \dirname(__DIR__).'/plugins';
        if (is_dir($local)) {
            return $local;
        }

        return null;
    }
}
