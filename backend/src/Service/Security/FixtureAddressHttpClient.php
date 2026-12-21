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
 * request that carries that answer as the pin of its own host and reaches the
 * real transport would open a connection to the live web and wait for it to
 * time out. No server stands behind such a name, so the request fails here at
 * once, with the words of an unknown host, and nothing leaves the machine.
 *
 * The pin of another host in the same map does not stop a request. The
 * egress filter in front of this guard follows redirects itself, so every hop
 * arrives here as a request of its own.
 */
final readonly class FixtureAddressHttpClient implements HttpClientInterface
{
    /**
     * @param array<string, mixed> $defaults the `resolve` and `base_uri` options given through {@see withOptions()}
     */
    public function __construct(
        private HttpClientInterface $inner,
        private array $defaults = [],
    ) {
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $host = $this->inventedHost($url, $options);
        if (null !== $host) {
            throw new TransportException(sprintf('Could not resolve host: %s (the name exists only in tests)', $host));
        }

        return $this->inner->request($method, $url, $options);
    }

    public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    public function withOptions(array $options): static
    {
        $defaults = $this->defaults;
        if (\array_key_exists('base_uri', $options)) {
            $defaults['base_uri'] = $options['base_uri'];
        }
        $defaults['resolve'] = self::pins($options) + self::pins($defaults);

        return new self($this->inner->withOptions($options), $defaults);
    }

    /**
     * The host this request would reach at the invented address, or null. A
     * pin of the request wins over a default one, as in the transport. When
     * neither the URL nor a base URI names a host, the transport may still
     * know one, so every pin counts.
     *
     * @param array<string, mixed> $options
     */
    private function inventedHost(string $url, array $options): ?string
    {
        $pins = self::pins($options) + self::pins($this->defaults);
        $host = self::host($url) ?? self::host($options['base_uri'] ?? null) ?? self::host($this->defaults['base_uri'] ?? null);

        if (null === $host) {
            $pinned = array_search(FixtureHostResolver::PUBLIC_ADDRESS, $pins, true);

            return false === $pinned ? null : (string) $pinned;
        }

        return FixtureHostResolver::PUBLIC_ADDRESS === ($pins[$host] ?? null) ? $host : null;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed> host in its compared form => address
     */
    private static function pins(array $options): array
    {
        $resolve = $options['resolve'] ?? null;
        $pins = [];
        foreach (\is_array($resolve) ? $resolve : [] as $host => $address) {
            $pins[self::compared((string) $host)] = $address;
        }

        return $pins;
    }

    private static function host(mixed $url): ?string
    {
        $host = \is_string($url) ? parse_url($url, \PHP_URL_HOST) : null;

        return \is_string($host) && '' !== $host ? self::compared($host) : null;
    }

    /** Host names compare without case, brackets or the trailing dot. */
    private static function compared(string $host): string
    {
        return rtrim(strtolower(trim($host, '[]')), '.');
    }
}
