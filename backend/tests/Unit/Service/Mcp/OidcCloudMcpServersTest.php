<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Repository\McpServerConfigRepository;
use App\Service\Auth\OidcRequestToken;
use App\Service\Mcp\OidcCloudMcp;
use App\Service\Mcp\OidcCloudMcpServers;
use App\Service\PlatformLink\OidcCloud;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A person's built-in row for the paired cloud appears with their first
 * request that carries their identity provider sign-in, and follows the
 * configuration.
 */
final class OidcCloudMcpServersTest extends TestCase
{
    private const URL = 'http://10.1.2.3:8090/mcp';

    public function testThePersonGetsTheRowWithTheirFirstSignedInRequest(): void
    {
        $repository = $this->createMock(McpServerConfigRepository::class);
        $repository->expects(self::once())->method('findOidcByUser')->with(7)->willReturn([]);
        $saved = null;
        $repository->expects(self::once())->method('save')->willReturnCallback(static function (McpServerConfig $server) use (&$saved): void {
            $saved = $server;
        });

        $server = $this->servers($repository, 'idp-token')->ensureFor(7);

        self::assertSame($saved, $server);
        self::assertSame(7, $server->getUserId());
        self::assertSame('OpenCloud', $server->getName());
        self::assertSame(self::URL, $server->getUrl());
        self::assertTrue($server->isOidc());
        self::assertTrue($server->isEnabled());
        self::assertFalse($server->hasAuthToken());
    }

    public function testARowInLineWithTheConfigurationIsLeftAlone(): void
    {
        $row = self::row(self::URL, 11);
        $row->setEnabled(false);
        $repository = $this->createMock(McpServerConfigRepository::class);
        $repository->method('findOidcByUser')->willReturn([$row]);
        $repository->expects(self::never())->method('save');

        self::assertSame($row, $this->servers($repository, 'idp-token')->ensureFor(7));
        self::assertFalse($row->isEnabled());
    }

    public function testTheRowFollowsANewAddressAndATwinIsRemoved(): void
    {
        $row = self::row('http://10.9.9.9:8090/mcp', 11);
        $twin = self::row(self::URL, 12);
        $repository = $this->createMock(McpServerConfigRepository::class);
        $repository->method('findOidcByUser')->willReturn([$row, $twin]);
        $repository->expects(self::once())->method('remove')->with($twin);
        $repository->expects(self::once())->method('save')->with($row);

        self::assertSame($row, $this->servers($repository, 'idp-token')->ensureFor(7));
        self::assertSame(self::URL, $row->getUrl());
    }

    public function testNothingIsCreatedWithoutTheSignIn(): void
    {
        $repository = $this->createMock(McpServerConfigRepository::class);
        $repository->expects(self::never())->method('findOidcByUser');
        $repository->expects(self::never())->method('save');

        self::assertNull($this->servers($repository, null)->ensureFor(7));
    }

    public function testNothingIsCreatedWhileTheCloudMcpIsOff(): void
    {
        $repository = $this->createMock(McpServerConfigRepository::class);
        $repository->expects(self::never())->method('save');
        $tokens = $this->createMock(OidcRequestToken::class);
        $tokens->expects(self::never())->method('accessTokenFor');
        $cloudMcp = new OidcCloudMcp(self::cloud(), new SsrfGuard(), $tokens, '');

        self::assertNull((new OidcCloudMcpServers($cloudMcp, $repository, $tokens, new NullLogger()))->ensureFor(7));
    }

    public function testAFailedWriteNeverBreaksTheCaller(): void
    {
        $repository = $this->createStub(McpServerConfigRepository::class);
        $repository->method('findOidcByUser')->willReturn([]);
        $repository->method('save')->willThrowException(new \RuntimeException('database is away'));

        self::assertNull($this->servers($repository, 'idp-token')->ensureFor(7));
    }

    private function servers(McpServerConfigRepository $repository, ?string $token): OidcCloudMcpServers
    {
        $tokens = $this->createStub(OidcRequestToken::class);
        $tokens->method('accessTokenFor')->willReturn($token);

        return new OidcCloudMcpServers(
            new OidcCloudMcp(self::cloud(), new SsrfGuard(), $tokens, self::URL),
            $repository,
            $tokens,
            new NullLogger(),
        );
    }

    private static function cloud(): OidcCloud
    {
        return new OidcCloud('opencloud', 'https://cloud.example.com', 'synaplan-opencloud');
    }

    private static function row(string $url, int $id): McpServerConfig
    {
        $row = (new McpServerConfig())->setUserId(7)->setName('OpenCloud')->setUrl($url)->setAuthMode(McpServerConfig::AUTH_MODE_OIDC);
        (new \ReflectionProperty($row, 'id'))->setValue($row, $id);

        return $row;
    }
}
