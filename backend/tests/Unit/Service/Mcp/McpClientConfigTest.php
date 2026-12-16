<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Repository\ConfigRepository;
use App\Service\Mcp\McpClientConfig;
use PHPUnit\Framework\TestCase;

final class McpClientConfigTest extends TestCase
{
    private string|false $savedGetenv = false;

    private mixed $savedEnv = null;

    private bool $hadEnv = false;

    protected function setUp(): void
    {
        $key = McpClientConfig::ENV_OIDC_CLOUD_MCP_URL;
        $this->savedGetenv = getenv($key);
        $this->hadEnv = \array_key_exists($key, $_ENV);
        $this->savedEnv = $_ENV[$key] ?? null;
    }

    protected function tearDown(): void
    {
        $key = McpClientConfig::ENV_OIDC_CLOUD_MCP_URL;
        if ($this->hadEnv) {
            $_ENV[$key] = $this->savedEnv;
        } else {
            unset($_ENV[$key]);
        }
        putenv(false === $this->savedGetenv ? $key : $key.'='.$this->savedGetenv);
    }

    public function testAToolCallMayStayQuietForAMinuteAndAnOperatorValueIsKeptWithinBounds(): void
    {
        $timeout = function (?string $value): int {
            $repo = $this->createStub(ConfigRepository::class);
            $repo->method('getValue')->willReturn($value);

            return (new McpClientConfig($repo))->nodeTimeoutSeconds();
        };

        self::assertSame(60, $timeout(null));
        self::assertSame(200, $timeout('200'));
        self::assertSame(300, $timeout('9999'));
        self::assertSame(3, $timeout('0'));
        self::assertSame(60, $timeout('1m'), 'a value that is no whole number is no timeout');
        self::assertSame(60, $timeout('abc'));
        self::assertSame(90, $timeout(' 90 '));
    }

    public function testOAuthConnectorsDefaultOffAndSurviveAnOperatorOverride(): void
    {
        $repo = $this->createMock(ConfigRepository::class);
        $repo->method('getValue')->willReturn(null);

        self::assertFalse((new McpClientConfig($repo))->isOAuthConnectorsEnabled());

        $on = $this->createMock(ConfigRepository::class);
        $on->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $key): ?string => 0 === $owner && 'OAUTH_CONNECTORS_ENABLED' === $key ? '1' : null
        );
        self::assertTrue((new McpClientConfig($on))->isOAuthConnectorsEnabled());

        $off = $this->createMock(ConfigRepository::class);
        $off->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $key): ?string => 0 === $owner && 'OAUTH_CONNECTORS_ENABLED' === $key ? '0' : null
        );
        self::assertFalse((new McpClientConfig($off))->isOAuthConnectorsEnabled());
    }

    public function testABlankOrInvalidPairedCloudAddressIsRefusedAndARealOneIsKept(): void
    {
        $this->withoutPinnedAddress();

        self::assertNull(McpClientConfig::problemWith(McpClientConfig::FIELD_OIDC_CLOUD_MCP_URL, ''));
        self::assertNull(McpClientConfig::problemWith(McpClientConfig::FIELD_OIDC_CLOUD_MCP_URL, 'http://opencloud-mcp:8090/mcp'));
        self::assertNotNull(McpClientConfig::problemWith(McpClientConfig::FIELD_OIDC_CLOUD_MCP_URL, 'not a url'));
        self::assertNull(McpClientConfig::problemWith('MCP_CLIENT_ENABLED', 'true'));
    }

    public function testTheEnvironmentAddressBlocksAManualSave(): void
    {
        $this->withoutPinnedAddress();
        putenv(McpClientConfig::ENV_OIDC_CLOUD_MCP_URL.'=http://opencloud-mcp:8090/mcp');

        try {
            self::assertSame('http://opencloud-mcp:8090/mcp', McpClientConfig::pinnedOidcCloudMcpUrl());
            self::assertNotNull(McpClientConfig::problemWith(McpClientConfig::FIELD_OIDC_CLOUD_MCP_URL, 'http://10.1.2.3:8090/mcp'));
        } finally {
            $this->withoutPinnedAddress();
        }
    }

    private function withoutPinnedAddress(): void
    {
        unset($_ENV[McpClientConfig::ENV_OIDC_CLOUD_MCP_URL], $_SERVER[McpClientConfig::ENV_OIDC_CLOUD_MCP_URL]);
        putenv(McpClientConfig::ENV_OIDC_CLOUD_MCP_URL);
    }
}
