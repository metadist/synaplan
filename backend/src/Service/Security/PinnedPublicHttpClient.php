<?php

declare(strict_types=1);

namespace App\Service\Security;

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * An HTTP client for addresses a person typed: every request is checked by
 * {@see SsrfGuard} and connects to the address the guard accepted.
 *
 * The host name is resolved once. Without the pin the client would resolve
 * it again when it connects, and that second answer could differ from the
 * one that was checked. A `resolve` option of the caller is replaced.
 */
final readonly class PinnedPublicHttpClient implements HttpClientInterface
{
    public function __construct(
        private HttpClientInterface $inner,
        private SsrfGuard $ssrfGuard,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if ($this->ssrfGuard->isBlockedUrl($url)) {
            throw new TransportException('The address is not allowed (private or invalid target).');
        }
        unset($options['resolve']);
        try {
            $options = $this->ssrfGuard->pinnedResolveOption($url) + $options;
        } catch (BlockedAddressException $e) {
            throw new TransportException('The address is not allowed (private or invalid target).', 0, $e);
        }

        return $this->inner->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self($this->inner->withOptions($options), $this->ssrfGuard);
    }
}
