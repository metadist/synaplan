<?php

declare(strict_types=1);

namespace App\Service\Http;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Reports the open requests of the shared HTTP client to the
 * {@see ConnectionHeartbeat}. The model providers send through this client
 * (only Triton speaks gRPC), so none of them has to know about it. The
 * priority puts it next to the transport, below the egress filter: each hop
 * of a redirect counts too.
 */
#[AsDecorator(decorates: 'http_client', priority: 10)]
final class HeartbeatHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    public function __construct(
        #[AutowireDecorated]
        HttpClientInterface $client,
        private readonly ConnectionHeartbeat $heartbeat,
    ) {
        $this->client = $client;
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->client->request($method, $url, $this->heartbeat->on($options));
    }
}
