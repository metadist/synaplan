<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Repository\ConfigRepository;
use App\Service\Auth\OidcRequestToken;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\OidcCloudMcp;
use App\Service\PlatformLink\OidcCloud;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The paired cloud's MCP server: on only with the cloud, trusted at exactly
 * the configured address, signed in with the owner's own token and nothing
 * else.
 */
final class OidcCloudMcpTest extends TestCase
{
    private const URL = 'http://10.1.2.3:8090/mcp';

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

    public function testASavedAddressIsUsedOnTheNextCallWhenTheEnvironmentDoesNotPinOne(): void
    {
        $this->withoutPinnedAddress();
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn('http://10.9.9.9:8090/mcp');
        $cloudMcp = new OidcCloudMcp(self::cloud(), new SsrfGuard(), $this->tokens(null), '', $config);

        self::assertSame('http://10.9.9.9:8090/mcp', $cloudMcp->url());
        self::assertTrue($cloudMcp->isEnabled());
        self::assertTrue($cloudMcp->manages(self::server('http://10.9.9.9:8090/mcp')));
    }

    public function testTheEnvironmentAddressWinsOverASavedOne(): void
    {
        $this->withoutPinnedAddress();
        putenv(McpClientConfig::ENV_OIDC_CLOUD_MCP_URL.'=http://10.1.2.3:8090/mcp');
        try {
            $config = $this->createStub(ConfigRepository::class);
            $config->method('getValue')->willReturn('http://10.9.9.9:8090/mcp');
            $cloudMcp = new OidcCloudMcp(self::cloud(), new SsrfGuard(), $this->tokens(null), '', $config);

            self::assertSame('http://10.1.2.3:8090/mcp', $cloudMcp->url());
        } finally {
            $this->withoutPinnedAddress();
        }
    }

    public function testItIsOffWithoutAnAddressOrWithoutTheCloud(): void
    {
        self::assertTrue($this->cloudMcp(self::URL)->isEnabled());
        self::assertFalse($this->cloudMcp('')->isEnabled());
        self::assertFalse($this->cloudMcp('ftp://10.1.2.3/mcp')->isEnabled());
        self::assertFalse($this->cloudMcp('not a url')->isEnabled());
        self::assertFalse((new OidcCloudMcp(new OidcCloud('', '', ''), new SsrfGuard(), $this->tokens(null), self::URL))->isEnabled());
    }

    public function testItIsNamedAfterTheCloudAndShownAtTheCloudsOwnAddress(): void
    {
        $cloudMcp = $this->cloudMcp(self::URL);

        self::assertSame('OpenCloud', $cloudMcp->name());
        self::assertSame('https://cloud.example.com', $cloudMcp->publicUrl());
    }

    public function testOnlyABuiltInRowAtTheConfiguredAddressIsManaged(): void
    {
        $cloudMcp = $this->cloudMcp(self::URL);

        self::assertTrue($cloudMcp->manages(self::server(self::URL)));
        self::assertFalse($cloudMcp->manages(self::server('http://10.1.2.4:8090/mcp')));
        // A row a person added themselves gains nothing from pointing at the same address.
        self::assertFalse($cloudMcp->manages(self::server(self::URL, McpServerConfig::AUTH_MODE_BEARER)));
        self::assertFalse($this->cloudMcp('')->manages(self::server(self::URL)));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function addresses(): iterable
    {
        yield 'private network' => ['http://10.1.2.3:8090/mcp', '10.1.2.3'];
        yield 'public address' => ['https://8.8.8.8/mcp', '8.8.8.8'];
        yield 'cloud metadata' => ['http://169.254.169.254/mcp', null];
        yield 'loopback' => ['http://127.0.0.1:8090/mcp', null];
        yield 'localhost' => ['http://localhost:8090/mcp', null];
        yield 'ipv6 loopback' => ['http://[::1]:8090/mcp', null];
        yield 'ipv6 link-local' => ['http://[fe80::1]:8090/mcp', null];
    }

    #[DataProvider('addresses')]
    public function testTheConnectionIsPinnedToAnOperatorNetworkAddressOnly(string $url, ?string $expected): void
    {
        self::assertSame($expected, $this->cloudMcp($url)->pinnedAddress(self::server($url)));
    }

    public function testARowThatIsNotManagedHasNoAddress(): void
    {
        self::assertNull($this->cloudMcp(self::URL)->pinnedAddress(self::server('http://10.1.2.4:8090/mcp')));
    }

    public function testTheBearerIsTheOwnersTokenOfTheRunningRequest(): void
    {
        $tokens = $this->createMock(OidcRequestToken::class);
        $tokens->expects(self::once())->method('accessTokenFor')->with(7, false)->willReturn('idp-token');
        $cloudMcp = new OidcCloudMcp(self::cloud(), new SsrfGuard(), $tokens, self::URL);

        self::assertSame('idp-token', $cloudMcp->bearer(self::server(self::URL)));
    }

    public function testWithoutASignInThereIsNoBearerAndTheRowIsNotUsable(): void
    {
        $cloudMcp = $this->cloudMcp(self::URL);

        self::assertFalse($cloudMcp->isUsable(self::server(self::URL)));
        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('Sign in again');
        $cloudMcp->bearer(self::server(self::URL));
    }

    public function testARowAtAnotherAddressNeverGetsTheToken(): void
    {
        $tokens = $this->createMock(OidcRequestToken::class);
        $tokens->expects(self::never())->method('accessTokenFor');
        $cloudMcp = new OidcCloudMcp(self::cloud(), new SsrfGuard(), $tokens, self::URL);

        $this->expectException(McpClientException::class);
        $cloudMcp->bearer(self::server('https://8.8.8.8/mcp'));
    }

    private function withoutPinnedAddress(): void
    {
        unset($_ENV[McpClientConfig::ENV_OIDC_CLOUD_MCP_URL], $_SERVER[McpClientConfig::ENV_OIDC_CLOUD_MCP_URL]);
        putenv(McpClientConfig::ENV_OIDC_CLOUD_MCP_URL);
    }

    private function cloudMcp(string $url, ?string $token = null): OidcCloudMcp
    {
        return new OidcCloudMcp(self::cloud(), new SsrfGuard(), $this->tokens($token), $url);
    }

    private function tokens(?string $token): OidcRequestToken
    {
        $tokens = $this->createStub(OidcRequestToken::class);
        $tokens->method('accessTokenFor')->willReturn($token);

        return $tokens;
    }

    private static function cloud(): OidcCloud
    {
        return new OidcCloud('opencloud', 'https://cloud.example.com', 'synaplan-opencloud');
    }

    private static function server(string $url, string $authMode = McpServerConfig::AUTH_MODE_OIDC): McpServerConfig
    {
        return (new McpServerConfig())->setUserId(7)->setName('OpenCloud')->setUrl($url)->setAuthMode($authMode);
    }
}
