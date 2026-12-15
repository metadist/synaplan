<?php

declare(strict_types=1);

namespace App\Service\Dropbox;

use App\Entity\Connection;
use App\Service\Http\MovingUpload;
use App\Service\OAuth\ConnectionAccessTokenProvider;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Thin Dropbox API client for a user-owned connection (connector plan 07 C13).
 *
 * Same discipline as {@see \App\Service\Microsoft\GraphClient}: fixed hosts
 * (never user-supplied, so no SSRF guard), one 401 retry after a forced token
 * refresh, and bounded 429/5xx retries honoring `Retry-After` — Dropbox
 * throttles per app, so a client that hammers on 429 degrades every user of
 * the installation.
 */
final readonly class DropboxClient
{
    private const RPC_BASE_URL = 'https://api.dropboxapi.com/2';
    private const CONTENT_BASE_URL = 'https://content.dropboxapi.com/2';

    /** Dropbox may stay silent this long, and an upload may stand still this long. */
    private const TIMEOUT_SECONDS = 30.0;

    /**
     * The longest one file may take, with all retries. 100 MB fit at 6 Mbit/s.
     * A chat step holds its run for 240 seconds, so the limit stays well below
     * that. A caller with less time passes its own limit.
     */
    public const UPLOAD_SECONDS = 150;

    /** Bounded: a scheduled run must fail honestly rather than sit in a retry loop. */
    private const MAX_RETRIES = 2;
    private const MAX_RETRY_DELAY_SECONDS = 10;

    /** Single-call upload cap documented by Dropbox is 150 MB; stay well below. */
    public const MAX_UPLOAD_BYTES = 100 * 1024 * 1024;

    /** Enough for Dropbox's plain-text rejection reason, short enough for a log line. */
    private const MAX_ERROR_BODY_CHARS = 300;

    /**
     * @param (\Closure(int): void)|null $sleeper Overridden in tests so the
     *                                            throttling path can be exercised without real delays
     */
    public function __construct(
        private HttpClientInterface $httpClient,
        private ConnectionAccessTokenProvider $tokens,
        private LoggerInterface $logger,
        private ?\Closure $sleeper = null,
        private float $timeoutSeconds = self::TIMEOUT_SECONDS,
    ) {
    }

    /**
     * Account behind the connection — used to name it after consent and as the
     * cheapest possible "does this still work?" probe.
     *
     * @return array{accountId: string, name: string, email: string}
     */
    public function currentAccount(Connection $connection): array
    {
        $data = $this->request($connection, 'POST', self::RPC_BASE_URL.'/users/get_current_account', [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => 'null',
        ]);

        $name = '';
        if (is_array($data['name'] ?? null) && is_string($data['name']['display_name'] ?? null)) {
            $name = $data['name']['display_name'];
        }

        return [
            'accountId' => is_string($data['account_id'] ?? null) ? $data['account_id'] : '',
            'name' => $name,
            'email' => is_string($data['email'] ?? null) ? $data['email'] : '',
        ];
    }

    /**
     * Upload one file (scoped `files.content.write`).
     *
     * `autorename` maps the registry's `rename` conflict policy onto Dropbox's
     * native behavior ("name (2).ext" server-side); `overwrite` uses the
     * overwrite write mode instead. Parent folders are created implicitly.
     *
     * @param string $remotePath absolute Dropbox path, e.g. "/Synaplan/report.docx"
     * @param int    $maxSeconds ends the upload earlier than {@see self::UPLOAD_SECONDS}
     *
     * @return array{path: string, name: string} the path/name Dropbox actually stored
     *
     * @throws DropboxException
     * @throws \App\Service\OAuth\OAuthReauthRequiredException when the user must consent again
     * @throws \App\Service\OAuth\OAuthException               on a transient token failure
     */
    public function upload(Connection $connection, string $content, string $remotePath, bool $overwrite = false, int $maxSeconds = self::UPLOAD_SECONDS): array
    {
        $apiArg = json_encode([
            'path' => $remotePath,
            'mode' => $overwrite ? 'overwrite' : 'add',
            'autorename' => !$overwrite,
            'mute' => true,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $data = $this->request($connection, 'POST', self::CONTENT_BASE_URL.'/files/upload', [
            'headers' => [
                'Content-Type' => 'application/octet-stream',
                // Non-ASCII path characters must be escaped in this header
                // (HTTP headers are ASCII); JSON \uXXXX escapes do exactly that.
                'Dropbox-API-Arg' => $this->headerSafeJson($apiArg),
            ],
            'body' => $content,
        ], max(1, min($maxSeconds, self::UPLOAD_SECONDS)));

        return [
            'path' => is_string($data['path_display'] ?? null) ? $data['path_display'] : $remotePath,
            'name' => is_string($data['name'] ?? null) ? $data['name'] : basename($remotePath),
        ];
    }

    /** JSON with all non-ASCII characters \u-escaped, safe for an HTTP header value. */
    private function headerSafeJson(string $json): string
    {
        return preg_replace_callback(
            '/[\x7f-\x{10ffff}]/u',
            static fn (array $match): string => trim((string) json_encode($match[0]), '"'),
            $json,
        ) ?? $json;
    }

    /**
     * @param array{headers: array<string, string>, body: string} $options
     * @param int|null                                            $uploadSeconds set for an upload: the longest it may take with all retries
     *
     * @return array<string, mixed>
     */
    private function request(Connection $connection, string $method, string $url, array $options, ?int $uploadSeconds = null): array
    {
        $until = null === $uploadSeconds ? null : microtime(true) + $uploadSeconds;
        $token = $this->tokens->accessTokenFor($connection);
        $retriedAfter401 = false;

        for ($attempt = 0;; ++$attempt) {
            $startedAt = microtime(true);
            try {
                $response = $this->send($method, $url, [
                    'headers' => $options['headers'] + ['Authorization' => 'Bearer '.$token],
                    'body' => $options['body'],
                    'timeout' => $this->timeoutSeconds,
                    'max_redirects' => 0,
                ], $until);

                $status = $response->getStatusCode();
                $raw = $response->getContent(false);
                $headers = $response->getHeaders(false);
                $retryAfter = $headers['retry-after'][0] ?? null;
                $requestId = $headers['x-dropbox-request-id'][0] ?? null;
            } catch (TransportExceptionInterface $e) {
                throw new DropboxException('Could not reach Dropbox: '.$e->getMessage(), '', 0, $e);
            }

            if ($status >= 200 && $status < 300) {
                $decoded = json_decode($raw, true);

                return is_array($decoded) ? $decoded : [];
            }

            // A token can be revoked between our expiry check and the call.
            // Dropbox is the authority, so trust its 401 once and refresh.
            if (401 === $status && !$retriedAfter401) {
                $retriedAfter401 = true;
                $token = $this->tokens->refreshNow($connection);
                continue;
            }

            $delay = $this->retryDelay($retryAfter, $attempt);
            // The next attempt takes about as long as this one did.
            $timeIsLeft = null === $until || 2 * microtime(true) - $startedAt + $delay < $until;
            if ((429 === $status || $status >= 500) && $attempt < self::MAX_RETRIES && $timeIsLeft) {
                $this->sleepBeforeRetry($delay, $status, $connection);
                continue;
            }

            throw $this->describeFailure($status, $raw, $requestId);
        }
    }

    /**
     * @param array<string, mixed> $options
     * @param float|null           $until   set for an upload: when it has to end
     *
     * @throws TransportExceptionInterface
     */
    private function send(string $method, string $url, array $options, ?float $until): ResponseInterface
    {
        if (null === $until) {
            return $this->httpClient->request($method, $url, $options);
        }

        return MovingUpload::send(
            $this->httpClient,
            fn (array $uploadOptions): ResponseInterface => $this->httpClient->request($method, $url, $uploadOptions + $options),
            $this->timeoutSeconds,
            max(1, (int) ceil($until - microtime(true))),
        );
    }

    private function retryDelay(?string $retryAfter, int $attempt): int
    {
        $delay = null !== $retryAfter && ctype_digit(trim($retryAfter))
            ? (int) trim($retryAfter)
            : 2 ** $attempt;

        return max(1, min($delay, self::MAX_RETRY_DELAY_SECONDS));
    }

    private function sleepBeforeRetry(int $delay, int $status, Connection $connection): void
    {
        $this->logger->info('Dropbox asked us to slow down', [
            'connection_id' => $connection->getId(),
            'status' => $status,
            'delay_seconds' => $delay,
        ]);

        null !== $this->sleeper ? ($this->sleeper)($delay) : sleep($delay);
    }

    private function describeFailure(int $status, string $raw, ?string $requestId): DropboxException
    {
        $decoded = json_decode($raw, true);
        $summary = is_array($decoded) && is_string($decoded['error_summary'] ?? null)
            ? rtrim($decoded['error_summary'], '/.')
            : '';

        // Only the endpoint-specific errors answer in JSON. A malformed
        // request (400) answers in plain text — 'Error in call to API
        // function "files/upload": …' — which names the actual defect. Without
        // it the message degrades to a bare "HTTP 400" that cannot be acted on.
        $detail = '' !== $summary ? $summary : $this->bodySnippet($raw);

        return new DropboxException(
            sprintf(
                'Dropbox answered HTTP %d%s%s',
                $status,
                '' !== $detail ? ' ('.$detail.')' : '',
                null !== $requestId && '' !== $requestId ? ' [request-id '.$requestId.']' : '',
            ),
            $summary,
            $status,
        );
    }

    /**
     * One-line, bounded excerpt of a non-JSON error body. Dropbox echoes the
     * offending `Authorization` header back when it rejects it, so the bearer
     * token is stripped before this text can reach a log.
     */
    private function bodySnippet(string $raw): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $raw));
        $text = (string) preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $text);

        return mb_strlen($text) > self::MAX_ERROR_BODY_CHARS
            ? mb_substr($text, 0, self::MAX_ERROR_BODY_CHARS).'…'
            : $text;
    }
}
