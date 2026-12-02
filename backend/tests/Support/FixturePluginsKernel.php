<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\JsonSchemaConfigDumpPass;
use Symfony\Component\DependencyInjection\Compiler\PhpConfigReferenceDumpPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Boots the real application kernel against a fixture plugins directory, with a
 * unique cache/build dir so the container is compiled fresh for that plugin set
 * (and the plug-declaration compiler pass actually runs). Test-only.
 */
final class FixturePluginsKernel extends Kernel
{
    public function __construct(
        private readonly string $pluginsDir,
        private readonly string $uid,
    ) {
        parent::__construct('test', true);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/syn_fixture_plugins/'.$this->uid.'/cache';
    }

    public function getBuildDir(): string
    {
        return sys_get_temp_dir().'/syn_fixture_plugins/'.$this->uid.'/build';
    }

    public function boot(): void
    {
        // resolvePluginsDir() reads PLUGINS_DIR; set it before the parent boots
        // and discovers plugins / registers the compiler pass.
        putenv('PLUGINS_DIR='.$this->pluginsDir);
        $_ENV['PLUGINS_DIR'] = $this->pluginsDir;
        $_SERVER['PLUGINS_DIR'] = $this->pluginsDir;

        parent::boot();
    }

    /**
     * A debug kernel writes config/reference.php and config/schema.json when it
     * compiles. This kernel shares the project's config directory but loads
     * other plugins, so its copies differ from the application's. Writing them
     * would mark every other compiled container as stale, and each test process
     * would rebuild its container while the suite runs.
     */
    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $passes = $container->getCompilerPassConfig();
        $passes->setBeforeOptimizationPasses(array_values(array_filter(
            $passes->getBeforeOptimizationPasses(),
            self::keepsProjectConfig(...),
        )));
    }

    private static function keepsProjectConfig(CompilerPassInterface $pass): bool
    {
        return !$pass instanceof PhpConfigReferenceDumpPass
            && !$pass instanceof JsonSchemaConfigDumpPass;
    }

    public function shutdown(): void
    {
        parent::shutdown();

        putenv('PLUGINS_DIR');
        unset($_ENV['PLUGINS_DIR'], $_SERVER['PLUGINS_DIR']);
    }
}
