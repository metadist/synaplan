<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Mcp;

use App\Service\Egress\EgressHttpClient;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpOAuthConsentService;
use App\Service\Mcp\McpOAuthDiscovery;
use App\Service\Mcp\McpOAuthRegistration;
use App\Service\Mcp\McpOAuthTokenProvider;
use App\Service\OAuth\OAuthClient;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;

/**
 * Every outbound MCP request checks the resolved address when it connects,
 * not only when the address was saved, and goes through the egress filter
 * like every other outbound request.
 */
final class McpHttpClientWiringTest extends KernelTestCase
{
    public function testMcpServicesUseThePrivateNetworkGuard(): void
    {
        $container = static::getContainer();

        foreach ([McpClient::class, McpOAuthDiscovery::class, McpOAuthRegistration::class] as $id) {
            self::assertInstanceOf(NoPrivateNetworkHttpClient::class, $this->property($container->get($id), 'httpClient'), $id);
        }

        foreach ([McpOAuthConsentService::class, McpOAuthTokenProvider::class] as $id) {
            $oauth = $this->property($container->get($id), 'oauth');
            self::assertInstanceOf(OAuthClient::class, $oauth, $id);
            self::assertInstanceOf(NoPrivateNetworkHttpClient::class, $this->property($oauth, 'httpClient'), $id);
        }
    }

    public function testTheGuardWrapsTheEgressFilter(): void
    {
        $client = $this->property(static::getContainer()->get(McpClient::class), 'httpClient');
        self::assertInstanceOf(NoPrivateNetworkHttpClient::class, $client);

        $chain = [];
        for ($depth = 0; \is_object($client) && $depth < 6; ++$depth) {
            $chain[] = $client::class;
            if ($client instanceof EgressHttpClient) {
                return;
            }
            $client = $this->inner($client);
        }

        self::fail('MCP requests skip the egress filter: '.implode(' > ', $chain));
    }

    /** The client a decorator hands its requests to, or null at the transport. */
    private function inner(object $client): ?object
    {
        foreach (['client', 'inner'] as $name) {
            if (property_exists($client, $name)) {
                $inner = $this->property($client, $name);

                return \is_object($inner) ? $inner : null;
            }
        }

        return null;
    }

    private function property(object $service, string $name): mixed
    {
        return (new \ReflectionProperty($service, $name))->getValue($service);
    }
}
