<?php

declare(strict_types=1);

namespace App\Tests\Integration\Config;

use App\AI\Credential\ProviderKeyStore;
use App\Module\Gate\ModuleGateConfig;
use App\Module\ModuleRegistry;
use App\Plug\PlugKeyStore;
use App\Seed\BundledPluginSeeder;
use App\Seed\SeederInterface;
use App\Service\Guard\GuardChannel;
use App\Service\Guard\GuardConfig;
use App\Tests\Integration\Config\Support\StringUses;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every global setting an install receives is read by the code.
 *
 * A seeded or migrated BCONFIG row (owner 0) that nothing reads is a switch
 * an admin can turn without any effect. The seeders run here against the test
 * database, so a row added today is checked today, together with the rows the
 * migrations wrote.
 *
 * A setting counts as read when one file in `src/` uses its group and its
 * setting (or the dotted key), as a literal or through a class constant; see
 * {@see StringUses}. The code that only writes settings does not count. Three
 * kinds of key are built at runtime and checked against their builder: module
 * gates from the module registry, guard switches from the guard channels, and
 * plan limits from the rate-limit action they start with.
 */
final class GlobalSettingReadersTest extends KernelTestCase
{
    /**
     * Seeded rows that no code reads. This list only shrinks: wire the row
     * to its reader, or remove its seed line with a migration that deletes
     * it from existing installs.
     */
    private const UNREAD = [
        'SYSTEM_FLAGS.SMART_RATE_LIMITING_ENABLED' => 'Seeded by RateLimitConfigSeeder; no code reads it. Existing installs keep the row until a migration removes it.',
        'SYSTEM_FLAGS.RATE_LIMITING_DEBUG_MODE' => 'Seeded by RateLimitConfigSeeder; no code reads it. Existing installs keep the row until a migration removes it.',
        'RATELIMITS_ANONYMOUS.FILE_UPLOADS_TOTAL' => self::FILE_UPLOADS_UNCHECKED,
        'RATELIMITS_NEW.FILE_UPLOADS_TOTAL' => self::FILE_UPLOADS_UNCHECKED,
        'RATELIMITS_PRO.FILE_UPLOADS_MONTHLY' => self::FILE_UPLOADS_UNCHECKED,
        'RATELIMITS_TEAM.FILE_UPLOADS_MONTHLY' => self::FILE_UPLOADS_UNCHECKED,
        'RATELIMITS_BUSINESS.FILE_UPLOADS_MONTHLY' => self::FILE_UPLOADS_UNCHECKED,
    ];

    private const FILE_UPLOADS_UNCHECKED = 'Seeded by RateLimitConfigSeeder since 5953bf6a5; no rate-limit check uses the FILE_UPLOADS action. Uploads count against FILE_ANALYSIS (FileUploadService), so this is a second key that nothing reads.';

    /**
     * Credential stores: an admin saves one row per provider or plug, named
     * after its id. They hold keys, not settings, and tests save keys for
     * made-up providers.
     */
    private const KEY_STORES = [ProviderKeyStore::CONFIG_GROUP, PlugKeyStore::CONFIG_GROUP];

    /** Writes per-account plugin rows and links plugin files on disk; it seeds no global setting. */
    private const NOT_RUN = [BundledPluginSeeder::class];

    /** Code that writes settings without reading them: the seeders, the admin settings editor, the first-boot defaults. */
    private const WRITERS = ['Seed/', 'Service/Admin/SystemConfig/', 'Service/Setup/FreshInstallDefaults.php'];

    /** Plan limits are `RATELIMITS_<LEVEL>.<ACTION>_<PERIOD>`; RateLimitService reads every period of an action it checks. */
    private const RATE_LIMIT_GROUP_PREFIX = 'RATELIMITS_';
    private const RATE_LIMIT_PERIODS = ['TOTAL', 'HOURLY', 'DAILY', 'MONTHLY'];
    private const RATE_LIMIT_CHECK = '->checkLimit(';

    private static ?StringUses $uses = null;

    protected function setUp(): void
    {
        self::bootKernel();
        foreach (glob(\dirname(__DIR__, 3).'/src/Seed/*.php') ?: [] as $file) {
            $class = 'App\\Seed\\'.basename($file, '.php');
            if (!is_subclass_of($class, SeederInterface::class) || \in_array($class, self::NOT_RUN, true)) {
                continue;
            }
            $seeder = static::getContainer()->get($class);
            \assert($seeder instanceof SeederInterface);
            $seeder->seed();
        }
    }

    public function testEveryGlobalSettingHasAReader(): void
    {
        $unread = array_values(array_filter(
            $this->globalSettings(),
            fn (string $key): bool => !isset(self::UNREAD[$key]) && !$this->isRead($key),
        ));

        self::assertSame([], $unread, "Global settings that no code in src/ reads. Read them where they take effect, or stop seeding them:\n".implode("\n", $unread));
    }

    public function testEveryUnreadEntryIsStillSeededAndStillUnread(): void
    {
        $settings = $this->globalSettings();
        foreach (array_keys(self::UNREAD) as $key) {
            self::assertContains($key, $settings, "$key is no longer seeded; drop it from UNREAD.");
            self::assertFalse($this->isRead($key), "$key has a reader now; drop it from UNREAD.");
        }
    }

    /**
     * @return list<string> GROUP.SETTING of every owner-0 row
     */
    private function globalSettings(): array
    {
        $rows = static::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT DISTINCT BGROUP, BSETTING FROM BCONFIG WHERE BOWNERID = 0 ORDER BY BGROUP, BSETTING'
        );
        $rows = array_filter($rows, static fn (array $row): bool => !\in_array($row['BGROUP'], self::KEY_STORES, true));

        return array_values(array_map(static fn (array $row): string => $row['BGROUP'].'.'.$row['BSETTING'], $rows));
    }

    private function isRead(string $key): bool
    {
        [$group, $setting] = explode('.', $key, 2);
        $uses = self::uses();

        if (ModuleGateConfig::GROUP === $group && str_starts_with($setting, ModuleGateConfig::SETTING_PREFIX)) {
            $gates = array_map(ModuleGateConfig::settingFor(...), static::getContainer()->get(ModuleRegistry::class)->ids());

            return \in_array($setting, $gates, true);
        }
        if (GuardConfig::GROUP === $group && str_ends_with($setting, '_ENABLED')) {
            return \in_array($setting, array_map(static fn (GuardChannel $channel): string => $channel->enabledSetting(), GuardChannel::cases()), true);
        }
        if (str_starts_with($group, self::RATE_LIMIT_GROUP_PREFIX)) {
            $cut = strrpos($setting, '_');
            if (false !== $cut && \in_array(substr($setting, $cut + 1), self::RATE_LIMIT_PERIODS, true)) {
                return $uses->usedWhere(self::RATE_LIMIT_CHECK, substr($setting, 0, $cut)) || $uses->usedTogether($setting);
            }

            return $uses->usedTogether($setting);
        }

        return $uses->usedTogether($key) || $uses->usedTogether($group, $setting);
    }

    private static function uses(): StringUses
    {
        $src = \dirname(__DIR__, 3).'/src/';

        return self::$uses ??= StringUses::of($src, array_map(static fn (string $path): string => $src.$path, self::WRITERS));
    }
}
