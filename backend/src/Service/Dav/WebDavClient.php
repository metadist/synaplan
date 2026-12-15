<?php

declare(strict_types=1);

namespace App\Service\Dav;

use App\Service\Egress\EgressRefusedException;
use App\Service\Security\SsrfGuard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Minimal WebDAV client (connector plan 07 C10): PROPFIND to verify,
 * MKCOL to create folders, PUT to upload. One adapter covers Nextcloud,
 * ownCloud and any RFC 4918 server.
 *
 * Security posture per the connector sheet: HTTPS only, SSRF guard on every
 * request (the base URL is user-supplied), no redirects (a cross-host redirect
 * would replay the Basic credential elsewhere), and the credential never
 * appears in an exception message.
 *
 * Local Docker Nextcloud is the exception: both {@see $allowInsecureLocal}
 * and {@see $environment} === `dev` must be true. Production ignores the
 * flag even if an operator sets it by mistake.
 */
final readonly class WebDavClient
{
    /** A server may stay silent this long, and an upload may stand still this long. */
    private const TIMEOUT_SECONDS = 20.0;

    /**
     * The longest one upload may take. 100 MB, the most Synaplan saves, fit at
     * 6 Mbit/s. A chat step holds its run for 240 seconds, so the limit stays
     * well below that. A caller with less time passes its own limit.
     */
    public const UPLOAD_SECONDS = 150;

    public function __construct(
        private HttpClientInterface $httpClient,
        private SsrfGuard $ssrfGuard,
        #[Autowire(env: 'default::bool:DAV_ALLOW_INSECURE_LOCAL')]
        private bool $allowInsecureLocal = false,
        #[Autowire('%kernel.environment%')]
        private string $environment = 'prod',
        private float $timeoutSeconds = self::TIMEOUT_SECONDS,
    ) {
    }

    /**
     * True when the resource exists (PROPFIND Depth 0), false on 404.
     *
     * @throws DavException on any other failure
     */
    public function exists(DavTarget $target, string $path): bool
    {
        $response = $this->request($target, 'PROPFIND', $path, ['Depth' => '0']);
        if (404 === $response['status']) {
            return false;
        }
        $this->assertSuccess($response['status'], 'PROPFIND', $path);

        return true;
    }

    /**
     * Create a collection. An already-existing collection (405) is fine —
     * the caller only cares that the folder is there afterwards.
     *
     * @throws DavException
     */
    public function mkcol(DavTarget $target, string $path): void
    {
        $response = $this->request($target, 'MKCOL', $path);
        if (405 === $response['status']) {
            return;
        }
        $this->assertSuccess($response['status'], 'MKCOL', $path);
    }

    /**
     * Upload content. Returns the HTTP status (201 created / 204 overwritten),
     * or 412 when `If-None-Match: *` was requested and the resource exists —
     * the caller decides whether that is a conflict or an idempotent success.
     *
     * @param array<string, string> $extraHeaders
     * @param int                   $maxSeconds   ends the upload earlier than {@see self::UPLOAD_SECONDS}
     *
     * @throws DavException
     */
    public function put(DavTarget $target, string $path, string $content, string $contentType, array $extraHeaders = [], int $maxSeconds = self::UPLOAD_SECONDS): int
    {
        $headers = ['Content-Type' => $contentType] + $extraHeaders;
        $response = $this->request($target, 'PUT', $path, $headers, $content, max(1, min($maxSeconds, self::UPLOAD_SECONDS)));
        if (412 === $response['status'] && isset($extraHeaders['If-None-Match'])) {
            return 412;
        }
        $this->assertSuccess($response['status'], 'PUT', $path);

        return $response['status'];
    }

    /**
     * CalDAV REPORT (calendar-query and friends). Returns the raw multistatus
     * XML body.
     *
     * @throws DavException
     */
    public function report(DavTarget $target, string $path, string $xmlBody): string
    {
        $response = $this->request($target, 'REPORT', $path, [
            'Depth' => '1',
            'Content-Type' => 'application/xml; charset=utf-8',
        ], $xmlBody);
        $this->assertSuccess($response['status'], 'REPORT', $path);

        return $response['body'];
    }

    /**
     * Children of a folder. Each row is a file, not the folder itself.
     *
     * @return list<array{name: string, path: string, size: int}>
     *
     * @throws DavException
     */
    public function list(DavTarget $target, string $path): array
    {
        $response = $this->request($target, 'PROPFIND', $path, [
            'Depth' => '1',
            'Content-Type' => 'application/xml; charset=utf-8',
        ], <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <d:propfind xmlns:d="DAV:"><d:prop><d:displayname/><d:getcontentlength/><d:resourcetype/></d:prop></d:propfind>
            XML);
        $this->assertSuccess($response['status'], 'PROPFIND', $path);

        return $this->parseListing($response['body'], $path);
    }

    /**
     * @throws DavException when the server answers with an error or breaks
     *                      off, or the body grows past $maxBytes (0 means no cap)
     */
    public function get(DavTarget $target, string $path, int $maxBytes = 0): string
    {
        try {
            $response = $this->send($target, 'GET', $path);
            $this->assertSuccess($response->getStatusCode(), 'GET', $path);

            return $this->readCapped($response, $maxBytes);
        } catch (TransportExceptionInterface $e) {
            throw $this->unreachable($target, $e);
        }
    }

    /**
     * @return list<array{name: string, path: string, size: int}>
     */
    private function parseListing(string $xml, string $folder): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return [];
        }
        $out = [];
        $folderName = trim($folder, '/');
        foreach ($document->getElementsByTagNameNS('DAV:', 'response') as $response) {
            $href = '';
            $hrefNode = $response->getElementsByTagNameNS('DAV:', 'href')->item(0);
            if ($hrefNode instanceof \DOMNode) {
                $href = trim($hrefNode->textContent);
            }
            $filename = $this->hrefBasename($href);
            $props = $this->successfulProps($response);
            if ($props['collection'] || '' === $filename || str_contains($filename, '..')) {
                continue;
            }
            $name = '' !== $props['name'] ? $props['name'] : $filename;
            $out[] = [
                'name' => $name,
                'path' => trim($folderName.'/'.$filename, '/'),
                'size' => $props['size'],
            ];
        }

        return $out;
    }

    /**
     * @return array{name: string, size: int, collection: bool}
     */
    private function successfulProps(\DOMElement $response): array
    {
        $name = '';
        $size = 0;
        $collection = false;
        foreach ($response->getElementsByTagNameNS('DAV:', 'propstat') as $propstat) {
            if (!$this->propstatOk($propstat)) {
                continue;
            }
            $prop = $propstat->getElementsByTagNameNS('DAV:', 'prop')->item(0);
            if (!$prop instanceof \DOMElement) {
                continue;
            }
            $display = $prop->getElementsByTagNameNS('DAV:', 'displayname')->item(0);
            if ($display instanceof \DOMNode && '' !== trim($display->textContent)) {
                $name = trim($display->textContent);
            }
            $length = $prop->getElementsByTagNameNS('DAV:', 'getcontentlength')->item(0);
            if ($length instanceof \DOMNode && is_numeric(trim($length->textContent))) {
                $size = (int) trim($length->textContent);
            }
            $type = $prop->getElementsByTagNameNS('DAV:', 'resourcetype')->item(0);
            if ($type instanceof \DOMElement && $type->getElementsByTagNameNS('DAV:', 'collection')->length > 0) {
                $collection = true;
            }
        }

        return ['name' => $name, 'size' => $size, 'collection' => $collection];
    }

    private function propstatOk(\DOMElement $propstat): bool
    {
        $status = $propstat->getElementsByTagNameNS('DAV:', 'status')->item(0);
        if (!$status instanceof \DOMNode || '' === trim($status->textContent)) {
            return true;
        }

        return str_contains($status->textContent, '200');
    }

    private function hrefBasename(string $href): string
    {
        $path = parse_url($href, \PHP_URL_PATH);
        $path = is_string($path) && '' !== $path ? $path : $href;
        $name = rawurldecode(basename(rtrim($path, '/')));

        return str_contains($name, '/') || str_contains($name, '\\') ? '' : $name;
    }

    /**
     * @param array<string, string> $headers
     * @param int|null              $uploadSeconds set for an upload: the longest it may take
     *
     * @return array{status: int, body: string}
     *
     * @throws DavException
     */
    private function request(DavTarget $target, string $method, string $path, array $headers = [], ?string $body = null, ?int $uploadSeconds = null): array
    {
        try {
            $response = null === $uploadSeconds
                ? $this->send($target, $method, $path, $headers, $body)
                : $this->sendUpload($target, $method, $path, $headers, $body, $uploadSeconds);

            return [
                'status' => $response->getStatusCode(),
                'body' => $response->getContent(false),
            ];
        } catch (TransportExceptionInterface $e) {
            throw $this->unreachable($target, $e);
        }
    }

    /**
     * Returns once the server starts to answer. The HTTP client counts only
     * what the server sends, so to it a long upload looks like silence. Here
     * the wait starts again whenever more of the file has left.
     *
     * @param array<string, string> $headers
     *
     * @throws DavException
     * @throws TransportExceptionInterface
     */
    private function sendUpload(DavTarget $target, string $method, string $path, array $headers, ?string $body, int $maxSeconds): ResponseInterface
    {
        $sent = 0;
        $movedAt = microtime(true);
        $response = $this->send($target, $method, $path, $headers, $body, [
            'max_duration' => $maxSeconds,
            'on_progress' => static function (int $received, int $size, array $info) use (&$sent, &$movedAt): void {
                $now = (int) ($info['size_upload'] ?? 0);
                if ($now > $sent) {
                    $sent = $now;
                    $movedAt = microtime(true);
                }
            },
        ]);
        while (microtime(true) - $movedAt < $this->timeoutSeconds) {
            foreach ($this->httpClient->stream($response, $this->timeoutSeconds / 20) as $chunk) {
                if ($chunk->isTimeout()) {
                    continue;
                }
                if ($chunk->isFirst() || $chunk->isLast()) {
                    return $response;
                }
                if (null !== $chunk->getInformationalStatus()) {
                    // "102 Processing": the server is still at work.
                    $movedAt = microtime(true);
                }
            }
        }
        $response->cancel();

        throw new TimeoutException('The upload stopped moving.');
    }

    /**
     * The HTTP client is lazy: a refused connection, a timeout or a bad
     * certificate is thrown where the answer is read. The callers turn it into
     * a DavException through {@see unreachable}.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>  $options
     *
     * @throws DavException
     * @throws TransportExceptionInterface
     */
    private function send(DavTarget $target, string $method, string $path, array $headers = [], ?string $body = null, array $options = []): ResponseInterface
    {
        $url = $this->buildUrl($target->baseUrl, $path);
        $insecureLocal = $this->allowsInsecureLocal();
        $scheme = strtolower((string) parse_url($url, \PHP_URL_SCHEME));
        if ('https' !== $scheme && !($insecureLocal && 'http' === $scheme)) {
            throw new DavException(0, 'Only https:// WebDAV addresses are allowed');
        }
        if (!$insecureLocal && $this->ssrfGuard->isBlockedUrl($url)) {
            // One text for both: telling them apart would reveal which internal names exist.
            throw new DavException(0, sprintf('No public server was found at %s. Check the address for a typo. An address in a private or reserved network is blocked.', $target->host()));
        }

        return $this->httpClient->request($method, $url, $options + [
            'auth_basic' => [$target->username, $target->password],
            'headers' => $headers,
            'body' => $body ?? '',
            'timeout' => $this->timeoutSeconds,
            'max_redirects' => 0,
        ]);
    }

    /**
     * A sentence the user can act on. The client's own text stays out of it:
     * it carries the full address and can name an IP.
     */
    private function unreachable(DavTarget $target, TransportExceptionInterface $e): DavException
    {
        // The client ends its text with ` for "<address>"`. Without the address
        // a folder or host called "certificates" does not decide the reason.
        $detail = strtolower(str_ireplace($target->host(), '', explode(' for "', $e->getMessage())[0]));
        $reason = match (true) {
            $e instanceof EgressRefusedException => 'This installation does not allow connections to %s. An administrator has to allow this server.',
            $e instanceof TimeoutExceptionInterface, str_contains($detail, 'timed out') => '%s did not answer in time.',
            str_contains($detail, 'could not resolve host') => 'No server was found at %s. Check the address for a typo.',
            str_contains($detail, 'ssl certificate problem'), str_contains($detail, 'certificate subject name') => 'The security certificate of %s is not valid.',
            default => 'Could not reach %s. Check the address and that the server is running.',
        };

        return new DavException(0, sprintf($reason, $target->host()), $e);
    }

    /**
     * @throws DavException
     * @throws TransportExceptionInterface when the server breaks off; a part of
     *                                     a file is never returned as the file
     */
    private function readCapped(ResponseInterface $response, int $maxBytes): string
    {
        $body = '';
        foreach ($this->httpClient->stream($response) as $chunk) {
            $body .= $chunk->getContent();
            if ($maxBytes > 0 && strlen($body) > $maxBytes) {
                $response->cancel();
                throw new DavException(0, 'This file is larger than the limit and was not kept');
            }
        }

        return $body;
    }

    /**
     * Dev-only: a local Nextcloud on the Docker network is http + private-IP.
     * Both the env flag and kernel environment must agree — a leaked
     * DAV_ALLOW_INSECURE_LOCAL=1 in production is a no-op.
     */
    private function allowsInsecureLocal(): bool
    {
        return $this->allowInsecureLocal && 'dev' === $this->environment;
    }

    /**
     * Join the base URL and a relative path, encoding each path segment while
     * keeping the separators.
     */
    private function buildUrl(string $baseUrl, string $path): string
    {
        $url = rtrim($baseUrl, '/');
        $trimmed = trim($path, '/');
        if ('' === $trimmed) {
            return $url;
        }

        $segments = array_map(rawurlencode(...), explode('/', $trimmed));

        return $url.'/'.implode('/', $segments);
    }

    private function assertSuccess(int $status, string $method, string $path): void
    {
        // 2xx covers 207 Multi-Status, the success shape of PROPFIND/REPORT.
        if ($status >= 200 && $status < 300) {
            return;
        }

        throw new DavException($status, sprintf('%s on "%s" answered HTTP %d', $method, $path, $status));
    }
}
