<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Security;

use App\Service\Egress\EgressHttpClient;
use App\Service\Mcp\McpClient;
use App\Service\Security\FixtureAddressHttpClient;
use App\Service\Security\SsrfGuard;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * No test opens a connection for a host name that exists only in tests. The
 * resolver of the test environment invents an address for such a name, the
 * outbound clients pin their requests to it, and the transport guard refuses
 * the request before a socket opens.
 */
final class FixtureAddressHttpClientWiringTest extends KernelTestCase
{
    private const INVENTED_HOST = 'nowhere.fixture-address-wiring.example';

    public function testTheGuardSitsBetweenTheEgressFilterAndTheTransport(): void
    {
        $client = static::getContainer()->get('http_client');
        self::assertInstanceOf(EgressHttpClient::class, $client);

        $chain = [];
        for ($depth = 0; \is_object($client) && $depth < 8; ++$depth) {
            $chain[] = $client::class;
            $client = $this->inner($client);
        }

        self::assertContains(FixtureAddressHttpClient::class, $chain, implode(' > ', $chain));
        self::assertGreaterThan(
            array_search(EgressHttpClient::class, $chain, true),
            array_search(FixtureAddressHttpClient::class, $chain, true),
            'The egress filter decides before the guard answers: '.implode(' > ', $chain),
        );
    }

    public function testAPinnedRequestToAnInventedHostIsRefusedByTheGuard(): void
    {
        $container = static::getContainer();
        $url = 'https://'.self::INVENTED_HOST.'/mcp';
        $pin = $container->get(SsrfGuard::class)->pinnedResolveOption($url);
        self::assertNotSame([], $pin, 'The test resolver answers an unknown name.');

        $client = $container->get('http_client');
        self::assertInstanceOf(HttpClientInterface::class, $client);

        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessage('the name exists only in tests');
        $client->request('GET', $url, $pin);
    }

    public function testAnMcpRequestToAnInventedHostIsRefusedByTheGuard(): void
    {
        $client = (new \ReflectionProperty(McpClient::class, 'httpClient'))->getValue(static::getContainer()->get(McpClient::class));
        self::assertInstanceOf(HttpClientInterface::class, $client);

        $this->expectException(TransportExceptionInterface::class);
        $this->expectExceptionMessage('the name exists only in tests');
        $client->request('POST', 'https://'.self::INVENTED_HOST.'/mcp', ['json' => ['jsonrpc' => '2.0']]);
    }

    /** The client a decorator hands its requests to, or null at the transport. */
    private function inner(object $client): ?object
    {
        foreach (['client', 'inner'] as $name) {
            if (property_exists($client, $name)) {
                $inner = (new \ReflectionProperty($client, $name))->getValue($client);

                return \is_object($inner) ? $inner : null;
            }
        }

        return null;
    }
}
