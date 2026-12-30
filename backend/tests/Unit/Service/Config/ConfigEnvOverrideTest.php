<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Config;

use App\Model\ConfigEnvOverride;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigEnvOverrideTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function envVarNames(): iterable
    {
        yield 'plain group and setting' => ['IAM', 'DIRECTORY_GROUPS_CLAIM', 'CONFIG_IAM_DIRECTORY_GROUPS_CLAIM'];
        yield 'dotted setting is flattened' => ['TOOLS', 'POLICY.write', 'CONFIG_TOOLS_POLICY_WRITE'];
        yield 'setting that repeats the group' => ['BRANDING', 'BRAND_NAME', 'CONFIG_BRANDING_BRAND_NAME'];
        yield 'lowercase input is upper-cased' => ['digest', 'top_k', 'CONFIG_DIGEST_TOP_K'];
    }

    #[DataProvider('envVarNames')]
    public function testEnvVarNameIsDerivedFromTheBconfigKey(string $group, string $setting, string $expected): void
    {
        self::assertSame($expected, ConfigEnvOverride::envVarFor($group, $setting));
    }

    public function testUnsetVariableDoesNotPinTheSetting(): void
    {
        $env = new ConfigEnvOverride([]);

        self::assertNull($env->forced('IAM', 'EVERYONE_SHARES'));
        self::assertFalse($env->isPinned('IAM', 'EVERYONE_SHARES'));
    }

    public function testEmptyVariableDoesNotPinTheSetting(): void
    {
        $env = new ConfigEnvOverride(['CONFIG_IAM_EVERYONE_SHARES' => '   ']);

        self::assertNull($env->forced('IAM', 'EVERYONE_SHARES'));
    }

    public function testValueIsReturnedTrimmedAndVerbatim(): void
    {
        $env = new ConfigEnvOverride([
            'CONFIG_IAM_EVERYONE_SHARES' => ' admins_only ',
            'CONFIG_BRANDING_BRAND_NAME' => 'VS-AP Workplace',
            'CONFIG_DIGEST_MIN_SCORE' => '0.35',
        ]);

        self::assertSame('admins_only', $env->forced('IAM', 'EVERYONE_SHARES'));
        self::assertSame('VS-AP Workplace', $env->forced('BRANDING', 'BRAND_NAME'));
        self::assertSame('0.35', $env->forced('DIGEST', 'MIN_SCORE'));
        self::assertTrue($env->isPinned('DIGEST', 'MIN_SCORE'));
    }

    public function testOnlyTheMatchingVariableIsConsulted(): void
    {
        $env = new ConfigEnvOverride(['CONFIG_TOOLS_POLICY_WRITE' => 'block']);

        self::assertSame('block', $env->forced('TOOLS', 'POLICY.write'));
        self::assertNull($env->forced('TOOLS', 'POLICY.read'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function groupsOutsideTheAdminPage(): iterable
    {
        yield 'provider key store' => ['provider_keys', 'openai'];
        yield 'plug key store' => ['plug_keys', 'searxng'];
        yield 'rate limits' => ['RATELIMITS', 'FREE'];
    }

    #[DataProvider('groupsOutsideTheAdminPage')]
    public function testGroupsTheAdminPageDoesNotManageCannotBePinned(string $group, string $setting): void
    {
        $env = new ConfigEnvOverride([ConfigEnvOverride::envVarFor($group, $setting) => 'x']);

        self::assertFalse(ConfigEnvOverride::isOverridable($group, $setting));
        self::assertNull($env->forced($group, $setting));
    }

    /** @return iterable<string, array{string, string}> */
    public static function excludedKeys(): iterable
    {
        yield 'Microsoft 365 client secret is stored encrypted' => ['M365', 'CLIENT_SECRET'];
        yield 'Dropbox app secret is stored encrypted' => ['DROPBOX', 'APP_SECRET'];
        yield 'digest cursor is per-user bookkeeping' => ['DIGEST', 'CURSOR'];
    }

    #[DataProvider('excludedKeys')]
    public function testEncryptedValuesAndBookkeepingRowsCannotBePinned(string $group, string $setting): void
    {
        $env = new ConfigEnvOverride([ConfigEnvOverride::envVarFor($group, $setting) => 'x']);

        self::assertNull($env->forced($group, $setting));
    }

    public function testTheWatchLimitsOfCloudFilesArePinnableAndTheirSwitchHasOneName(): void
    {
        $env = new ConfigEnvOverride(['CONFIG_CLOUD_FILES_WATCHES_PER_PERSON' => '50', 'CONFIG_CLOUD_FILES_ENABLED' => '0']);

        self::assertSame('50', $env->forced('CLOUD_FILES', 'WATCHES_PER_PERSON'));
        self::assertNull($env->forced('CLOUD_FILES', 'ENABLED'));
    }

    public function testNeighbouringKeysOfAnExcludedOneStayPinnable(): void
    {
        $env = new ConfigEnvOverride(['CONFIG_M365_CLIENT_ID' => 'app-id', 'CONFIG_M365_CLIENT_SECRET' => 'secret']);

        self::assertSame('app-id', $env->forced('M365', 'CLIENT_ID'));
        self::assertNull($env->forced('M365', 'CLIENT_SECRET'));
    }
}
