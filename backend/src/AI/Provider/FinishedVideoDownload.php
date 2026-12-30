<?php

declare(strict_types=1);

namespace App\AI\Provider;

use App\AI\Exception\ProviderException;
use App\Service\Security\GuardedHttpFetch;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reads a finished video from the address its provider named.
 *
 * That address is a link into a file store, often a signed one:
 *   - It is read without the provider's key.
 *   - It must be https, and so must every address a redirect leads to.
 *     Redirects are followed here, one at a time, so that each is checked.
 *   - The download ends at {@see self::MAX_BYTES} and at the caller's time
 *     limit. That limit is for the whole download, redirects included.
 *   - A failure names the status or the kind of failure, never the address.
 */
final readonly class FinishedVideoDownload
{
    /**
     * The video is returned as one string, so it has to fit into PHP's memory
     * limit (512 MB) once. The caller lets go of it before the stored file is
     * read again ({@see \App\Service\Media\ContentCredentialsMark}), so
     * there are never two copies.
     */
    public const MAX_BYTES = 256 * 1024 * 1024;

    public const MAX_REDIRECTS = 5;

    private const TOO_SLOW = 'the video did not arrive in time';

    public function __construct(
        private HttpClientInterface $http,
        private ClockInterface $clock = new Clock(),
        private int $maxBytes = self::MAX_BYTES,
    ) {
    }

    /**
     * @param string $provider the provider's name, for the exception
     * @param string $label    the provider as the message spells it
     *
     * @throws ProviderException when nothing was downloaded
     */
    public function fetch(string $url, string $provider, string $label, int $timeoutSeconds): string
    {
        if (!self::isHttps($url)) {
            throw new ProviderException($label.' returned a video address that is not https.', $provider);
        }

        $deadline = $this->now() + $timeoutSeconds;
        try {
            for ($hop = 0; $hop <= self::MAX_REDIRECTS; ++$hop) {
                $remaining = $deadline - $this->now();
                if ($remaining <= 0) {
                    throw $this->failure($provider, $label, self::TOO_SLOW);
                }

                $response = $this->http->request('GET', $url, [
                    'timeout' => $remaining,
                    'max_duration' => $remaining,
                    'max_redirects' => 0,
                    // Asked for by name: left alone, the client keeps only text, JSON and XML.
                    'buffer' => true,
                ]);
                $status = $response->getStatusCode();
                $location = $status >= 300 && $status < 400 ? trim($response->getHeaders(false)['location'][0] ?? '') : '';
                if ('' === $location) {
                    return $this->body($response, $status, $deadline, $provider, $label);
                }

                $response->cancel();
                $url = GuardedHttpFetch::absoluteUrl($url, $location);
                if (!self::isHttps($url)) {
                    throw new ProviderException($label.' sent the video download to an address that is not https.', $provider);
                }
            }
        } catch (HttpExceptionInterface $e) {
            // The client ends a request at its time limit with a plain transport error.
            throw $this->failure($provider, $label, $this->now() >= $deadline ? self::TOO_SLOW : $e::class);
        }

        throw $this->failure($provider, $label, sprintf('more than %d redirects', self::MAX_REDIRECTS));
    }

    private function body(ResponseInterface $response, int $status, float $deadline, string $provider, string $label): string
    {
        if (200 !== $status) {
            $response->cancel();

            throw $this->failure($provider, $label, 'HTTP '.$status);
        }

        $tooLarge = sprintf('the video is larger than %d MiB', intdiv($this->maxBytes, 1024 * 1024));
        if ((int) ($response->getHeaders(false)['content-length'][0] ?? 0) > $this->maxBytes) {
            $response->cancel();

            throw $this->failure($provider, $label, $tooLarge);
        }

        // The parts are only counted here. The client keeps them (see 'buffer'),
        // on disk once they pass 2 MiB, and hands them over as one string at
        // the end: a string that grows part by part can need twice its size
        // while it grows.
        $size = 0;
        foreach ($this->http->stream($response, max(0.0, $deadline - $this->now())) as $chunk) {
            if ($chunk->isTimeout() || $this->now() > $deadline) {
                $response->cancel();

                throw $this->failure($provider, $label, self::TOO_SLOW);
            }

            $size += \strlen($chunk->getContent());
            if ($size > $this->maxBytes) {
                $response->cancel();

                throw $this->failure($provider, $label, $tooLarge);
            }
        }

        return 0 !== $size ? $response->getContent(false) : throw $this->failure($provider, $label, 'the answer was empty');
    }

    private function failure(string $provider, string $label, string $reason): ProviderException
    {
        return new ProviderException(sprintf('%s video download failed: %s', $label, $reason), $provider);
    }

    private static function isHttps(string $url): bool
    {
        return 0 === strncasecmp($url, 'https://', 8);
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
