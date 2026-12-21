<?php

declare(strict_types=1);

namespace App\Service\Security;

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Transport guard for the test environment only.
 *
 * {@see FixtureHostResolver} answers a host name that exists nowhere with one
 * public address, so the SSRF guard lets a test go on to its mocked client. A
 * request that carries that answer as its pin and reaches the real transport
 * would open a connection to the live web and wait for it to time out. No
 * server stands behind such a name, so the request fails here at once, with
 * the words of an unknown host, and nothing leaves the machine.
 */
final readonly class FixtureAddressHttpClient implements HttpClientInterface
{
    public function __construct(
        private HttpClientInterface $inner,
    ) {
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $pins = $options['resolve'] ?? null;
        if (is_array($pins)) {
            $host = array_search(FixtureHostResolver::PUBLIC_ADDRESS, $pins, true);
            if (false !== $host) {
                throw new TransportException(sprintf('Could not resolve host: %s (the name exists only in tests)', $host));
            }
        }

        return $this->inner->request($method, $url, $options);
    }

    public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    public function withOptions(array $options): static
    {
        return new self($this->inner->withOptions($options));
    }
}
