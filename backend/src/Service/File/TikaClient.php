<?php

namespace App\Service\File;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Apache Tika Client for document text extraction.
 *
 * Extracts plain text from documents (PDF, DOCX, XLSX, PPTX, etc.)
 * using Apache Tika server.
 */
class TikaClient
{
    private const RMETA_MAX_BYTES = 32 * 1024 * 1024;
    private const UNPACK_MAX_BYTES = 192 * 1024 * 1024;
    /** Answers about the file itself, such as one that is damaged or has a password. Any other 4xx is about the setup or the load. */
    private const REFUSES_THE_FILE = [400, 413, 415, 422];

    private bool $healthCheckDone = false;

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private string $tikaUrl,
        private int $tikaTimeoutMs,
        private int $tikaRetries,
        private int $tikaRetryBackoffMs,
        private ?string $tikaHttpUser,
        private ?string $tikaHttpPass,
    ) {
    }

    /**
     * Extract text from a file using Apache Tika.
     *
     * @param string      $absoluteFilePath Path to the file
     * @param string|null $mimeType         MIME type of the file
     *
     * @return array [text, meta] where meta contains endpoint, attempts, elapsed_ms, http_code; without a text
     *               also error, and refused when the error is about this file and stays the same later
     */
    public function extractText(string $absoluteFilePath, ?string $mimeType = null): array
    {
        $endpoint = rtrim($this->tikaUrl, '/').'/tika';

        // One-time health check
        $this->maybePingHealth();

        $found = is_file($absoluteFilePath);
        if (!$found || 0 === filesize($absoluteFilePath)) {
            $this->logger->warning('Tika: Input file missing or empty', ['file' => $absoluteFilePath]);

            // A file that is not there may be on a storage that is away just now.
            return [null, ['endpoint' => $this->tikaUrl, 'error' => 'File missing or empty', 'refused' => $found]];
        }

        $size = filesize($absoluteFilePath);
        $this->logger->debug('Tika pre-call', [
            'endpoint' => $endpoint,
            'mime' => $mimeType ?? 'auto-detect',
            'size' => $size,
            'file' => basename($absoluteFilePath),
        ]);

        $attempt = 0;
        $startTs = microtime(true);
        $lastError = '';
        $refused = false;

        while ($attempt <= $this->tikaRetries) {
            ++$attempt;
            try {
                $options = [
                    'headers' => [
                        'Accept' => 'text/plain',
                        'User-Agent' => 'synaplan-tika-client',
                        'Expect' => '', // Avoid 100-continue delay
                    ],
                    'body' => fopen($absoluteFilePath, 'r'),
                    'timeout' => $this->tikaTimeoutMs / 1000,
                ];

                if ($mimeType) {
                    $options['headers']['Content-Type'] = $mimeType;
                }

                if ($this->tikaHttpUser) {
                    $options['auth_basic'] = [$this->tikaHttpUser, $this->tikaHttpPass ?? ''];
                }

                $response = $this->httpClient->request('PUT', $endpoint, $options);
                $statusCode = $response->getStatusCode();
                $content = $this->content($response);

                $elapsedMs = (int) ((microtime(true) - $startTs) * 1000);

                $this->logger->info('Tika extraction success', [
                    'endpoint' => $endpoint,
                    'attempt' => $attempt,
                    'http_code' => $statusCode,
                    'elapsed_ms' => $elapsedMs,
                    'bytes' => strlen($content),
                ]);

                return [$content, [
                    'endpoint' => $this->tikaUrl,
                    'attempts' => $attempt,
                    'elapsed_ms' => $elapsedMs,
                    'http_code' => $statusCode,
                ]];
            } catch (TextTooLarge $e) {
                throw $e;
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                $refused = $e instanceof ClientExceptionInterface && \in_array($e->getResponse()->getStatusCode(), self::REFUSES_THE_FILE, true);
                $elapsedMs = (int) ((microtime(true) - $startTs) * 1000);

                $this->logger->warning('Tika extraction attempt failed', [
                    'endpoint' => $endpoint,
                    'attempt' => $attempt,
                    'elapsed_ms' => $elapsedMs,
                    'error' => $lastError,
                ]);

                if (!$this->isWorthRetrying($e)) {
                    break;
                }

                if ($attempt <= $this->tikaRetries && $this->tikaRetryBackoffMs > 0) {
                    usleep($this->tikaRetryBackoffMs * 1000);
                }
            }
        }

        return [null, ['endpoint' => $this->tikaUrl, 'attempts' => $attempt, 'error' => $lastError, 'refused' => $refused]];
    }

    /**
     * The whole answer, stopped as soon as it no longer fits into memory: a
     * small packed document can hold any amount of text.
     */
    private function content(ResponseInterface $response): string
    {
        // Throws for a 4xx or 5xx answer, as reading the body in one go does.
        $response->getHeaders();
        $content = '';
        foreach ($this->httpClient->stream($response) as $chunk) {
            $content .= $chunk->getContent();
            try {
                TextTooLarge::check(\strlen($content));
            } catch (TextTooLarge $e) {
                $response->cancel();

                throw $e;
            }
        }

        return $content;
    }

    /**
     * The same file gets the same answer. A refusal (4xx) or a timeout does
     * not change on a second try, and every try costs the person waiting for
     * their upload the full timeout again. A dropped connection or a 5xx can
     * be Tika restarting, so those are tried again.
     */
    private function isWorthRetrying(\Throwable $e): bool
    {
        return !$e instanceof ClientExceptionInterface && !$e instanceof TimeoutExceptionInterface;
    }

    /**
     * Tika's recursive metadata list for a file (`/rmeta/text`): the file
     * first, then every embedded part with its depth and path.
     *
     * The content type must be sent: without one the HTTP client labels the
     * body as a form, and Tika reads a mail as plain text with no parts.
     *
     * @return list<array<string, mixed>>|null null when Tika did not answer with a list
     */
    public function readParts(string $absoluteFilePath, string $contentType): ?array
    {
        $json = $this->download('/rmeta/text', $absoluteFilePath, $contentType, 'application/json', self::RMETA_MAX_BYTES);
        if (null === $json) {
            return null;
        }
        $raw = @file_get_contents($json);
        @unlink($json);
        if (false === $raw) {
            return null;
        }

        try {
            $list = json_decode($raw, true, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($list) || !array_is_list($list)) {
            return null;
        }

        return array_values(array_filter($list, static fn (mixed $entry): bool => \is_array($entry)));
    }

    /**
     * The parts embedded at depth one, as a zip Tika writes (`/unpack`).
     *
     * @return string|null path of a temporary zip the caller deletes; '' when there is nothing to unpack
     */
    public function unpackToFile(string $absoluteFilePath, string $contentType): ?string
    {
        return $this->download('/unpack', $absoluteFilePath, $contentType, 'application/zip', self::UNPACK_MAX_BYTES);
    }

    /**
     * PUT a file to Tika and stream the answer into a temporary file, never
     * keeping more than `$maxBytes`.
     *
     * @return string|null temporary path, '' for 204 No Content, null on failure
     */
    private function download(string $path, string $absoluteFilePath, string $contentType, string $accept, int $maxBytes): ?string
    {
        if (!$this->isEnabled() || !is_file($absoluteFilePath) || 0 === filesize($absoluteFilePath)) {
            return null;
        }

        $endpoint = rtrim($this->tikaUrl, '/').$path;
        $target = tempnam(sys_get_temp_dir(), 'tika');
        if (false === $target) {
            return null;
        }
        $input = fopen($absoluteFilePath, 'r');
        $out = fopen($target, 'w');
        if (false === $input || false === $out) {
            @unlink($target);

            return null;
        }

        $options = [
            'headers' => ['Content-Type' => $contentType, 'Accept' => $accept, 'User-Agent' => 'synaplan-tika-client', 'Expect' => ''],
            'body' => $input,
            'timeout' => $this->tikaTimeoutMs / 1000,
        ];
        if ($this->tikaHttpUser) {
            $options['auth_basic'] = [$this->tikaHttpUser, $this->tikaHttpPass ?? ''];
        }

        $ok = false;
        try {
            $response = $this->httpClient->request('PUT', $endpoint, $options);
            $status = $response->getStatusCode();
            if (204 === $status) {
                fclose($out);
                @unlink($target);

                return '';
            }
            if (200 === $status) {
                $written = 0;
                $ok = true;
                foreach ($this->httpClient->stream($response) as $chunk) {
                    $data = $chunk->getContent();
                    $written += \strlen($data);
                    if ($written > $maxBytes) {
                        $response->cancel();
                        $ok = false;
                        break;
                    }
                    fwrite($out, $data);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Tika request failed', ['endpoint' => $endpoint, 'error' => $e->getMessage()]);
            $ok = false;
        } finally {
            if (\is_resource($out)) {
                fclose($out);
            }
            if (\is_resource($input)) {
                fclose($input);
            }
        }

        if (!$ok) {
            @unlink($target);

            return null;
        }

        return $target;
    }

    /**
     * Check if Tika service is available.
     */
    private function maybePingHealth(): void
    {
        if ($this->healthCheckDone) {
            return;
        }

        $this->healthCheckDone = true;
        $healthUrl = rtrim($this->tikaUrl, '/').'/version';

        try {
            $options = ['timeout' => 3];
            if ($this->tikaHttpUser) {
                $options['auth_basic'] = [$this->tikaHttpUser, $this->tikaHttpPass ?? ''];
            }

            $start = microtime(true);
            $response = $this->httpClient->request('GET', $healthUrl, $options);
            $statusCode = $response->getStatusCode();
            $elapsed = (int) ((microtime(true) - $start) * 1000);

            $this->logger->debug('Tika health check', [
                'endpoint' => $healthUrl,
                'http_code' => $statusCode,
                'elapsed_ms' => $elapsed,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Tika health check failed', [
                'endpoint' => $healthUrl,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Check if Tika is enabled (URL is configured).
     */
    public function isEnabled(): bool
    {
        return !empty($this->tikaUrl) && 'disabled' !== $this->tikaUrl;
    }
}
