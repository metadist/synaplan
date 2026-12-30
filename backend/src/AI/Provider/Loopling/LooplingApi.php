<?php

declare(strict_types=1);

namespace App\AI\Provider\Loopling;

use App\AI\Exception\ProviderException;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The HTTP calls of {@see \App\AI\Provider\LooplingProvider}.
 *
 * An error in loopling's own envelope (`error.type` and `error.message`) is
 * final and nothing was charged. Two of them are not final for a submit: 409
 * (the first try under the same key cannot be read yet) and 500. Those two, a
 * page from a gateway and a lost connection leave open whether the render was
 * accepted, so the same body is sent again under the same `Idempotency-Key`,
 * which returns the first render instead of starting a second one.
 *
 * The key is only ever sent to {@see self::BASE_URL}.
 */
final readonly class LooplingApi
{
    public const BASE_URL = 'https://loopling.ai/v1';

    private const PROVIDER_NAME = 'loopling';
    private const SUBMIT_ATTEMPTS = 3;
    private const SUBMIT_UNCLEAR_STATUSES = [409, 500];

    // The upload and all submit attempts together stay under the 90 seconds
    // after which the reaper counts a silent media job as dead.
    private const TIMEOUT_SUBMIT_SECONDS = 15;
    private const TIMEOUT_UPLOAD_SECONDS = 30;
    private const TIMEOUT_POLL_SECONDS = 30;
    private const TIMEOUT_DOWNLOAD_SECONDS = 120;

    public function __construct(private HttpClientInterface $httpClient)
    {
    }

    /**
     * Submit a render, and send the same request again while it is unclear
     * whether it was accepted.
     *
     * @param array<string, mixed> $body
     * @param callable(): void     $pause waits before a repeat
     *
     * @return array<string, mixed> the accepted generation, with its `id`
     */
    public function submit(#[\SensitiveParameter] string $key, array $body, string $idempotencyKey, callable $pause): array
    {
        $status = 0;
        for ($attempt = 1; $attempt <= self::SUBMIT_ATTEMPTS; ++$attempt) {
            if ($attempt > 1) {
                $pause();
            }

            [$status, $data] = $this->send('POST', '/video/generations', $key, [
                'headers' => ['Idempotency-Key' => $idempotencyKey],
                'json' => $body,
                'timeout' => self::TIMEOUT_SUBMIT_SECONDS,
                'max_duration' => self::TIMEOUT_SUBMIT_SECONDS,
            ]);

            if ($status < 400 && is_string($data['id'] ?? null) && '' !== $data['id']) {
                return $data;
            }
            if (!in_array($status, self::SUBMIT_UNCLEAR_STATUSES, true)) {
                $this->throwWhenRefused($status, $data);
            }
        }

        // The render may be running and may be charged, so this must not read
        // like a refusal. The key finds the render again.
        throw new ProviderException('loopling did not confirm the video. It may still be rendering, and it may be charged.', self::PROVIDER_NAME, ['last_status' => $status, 'idempotency_key' => $idempotencyKey]);
    }

    /**
     * @return array<string, mixed>|null the generation as it is now, null when the request went unanswered: that says nothing about the render
     */
    public function generation(#[\SensitiveParameter] string $key, string $id): ?array
    {
        [$status, $data] = $this->send('GET', '/video/generations/'.rawurlencode($id), $key, ['timeout' => self::TIMEOUT_POLL_SECONDS]);
        if ($status < 500 && 429 !== $status) {
            $this->throwWhenRefused($status, $data);
        }

        return $status < 400 && is_string($data['status'] ?? null) ? $data : null;
    }

    /**
     * @return int the HTTP status: 200 when it was cancelled, 409 when the render had already started
     */
    public function cancel(#[\SensitiveParameter] string $key, string $id): int
    {
        return $this->send('POST', '/video/generations/'.rawurlencode($id).'/cancel', $key, ['timeout' => self::TIMEOUT_POLL_SECONDS])[0];
    }

    /**
     * Upload an image. The same bytes return the same id, so a repeated
     * submit keeps the same body.
     *
     * @return string the `file_…` id, accepted wherever an image URL goes
     */
    public function uploadImage(#[\SensitiveParameter] string $key, string $path, string $mimeType): string
    {
        // A neutral name: the name on disk can carry a user id.
        $form = new FormDataPart(['file' => DataPart::fromPath($path, 'frame', $mimeType)]);
        [$status, $data] = $this->send('POST', '/files', $key, [
            'headers' => $form->getPreparedHeaders()->toArray(),
            // As one string, so the request has a length: over HTTP/2, curl 8.7 (on macOS)
            // breaks a body that is sent without one.
            'body' => $form->bodyToString(),
            'timeout' => self::TIMEOUT_UPLOAD_SECONDS,
            'max_duration' => self::TIMEOUT_UPLOAD_SECONDS,
        ]);
        $this->throwWhenRefused($status, $data);

        $id = $data['id'] ?? null;
        if (!is_string($id) || '' === $id) {
            throw new ProviderException('loopling did not store the first frame. No video was requested.', self::PROVIDER_NAME, ['last_status' => $status]);
        }

        return $id;
    }

    /**
     * The result is a signed link, so it is read without the key and it stays
     * out of the error text.
     */
    public function download(string $url): string
    {
        if (!str_starts_with($url, 'https://')) {
            throw new ProviderException('loopling returned a video address that is not https.', self::PROVIDER_NAME);
        }

        try {
            $response = $this->httpClient->request('GET', $url, ['timeout' => self::TIMEOUT_DOWNLOAD_SECONDS]);
            $status = $response->getStatusCode();
            $bytes = 200 === $status ? $response->getContent(false) : '';
        } catch (HttpExceptionInterface $e) {
            throw new ProviderException('loopling video download failed: '.$e::class, self::PROVIDER_NAME);
        }

        if ('' === $bytes) {
            throw new ProviderException(sprintf('loopling video download failed: HTTP %d', $status), self::PROVIDER_NAME);
        }

        return $bytes;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, array<string, mixed>} the status (0 = no answer) and the JSON body (empty when it is not JSON)
     */
    private function send(string $method, string $path, #[\SensitiveParameter] string $key, array $options): array
    {
        $options['auth_bearer'] = $key;
        $options['max_redirects'] = 0;

        try {
            $response = $this->httpClient->request($method, self::BASE_URL.$path, $options);
            $status = $response->getStatusCode();
            $data = json_decode($response->getContent(false), true);
        } catch (HttpExceptionInterface) {
            return [0, []];
        }

        return [$status, is_array($data) ? $data : []];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function throwWhenRefused(int $status, array $data): void
    {
        $error = is_array($data['error'] ?? null) ? $data['error'] : [];
        if ($status < 400 || !is_string($error['type'] ?? null) || !is_string($error['message'] ?? null)) {
            return;
        }

        throw self::failure($error, $status);
    }

    /**
     * loopling's own words about a refused request or a failed render.
     *
     * @param array<string, mixed> $error  the `error` object
     * @param int                  $status the HTTP status, 0 for a render that failed after it was accepted
     */
    public static function failure(array $error, int $status = 0): ProviderException
    {
        $message = is_string($error['message'] ?? null) ? trim($error['message']) : '';
        $message = '' !== $message ? mb_substr($message, 0, ProviderException::TEXT_EXCERPT_CHARS) : 'The video could not be made.';
        $code = is_string($error['code'] ?? null) ? $error['code'] : '';

        if ('content_rejected' === $code) {
            return ProviderException::contentBlocked(self::PROVIDER_NAME, 'SAFETY', $message);
        }

        $context = ['error_code' => $code];
        if (is_string($error['request_id'] ?? null)) {
            $context['request_id'] = $error['request_id'];
        }
        if ($status > 0) {
            $context['status_code'] = $status;
        }

        return new ProviderException('loopling: '.$message, self::PROVIDER_NAME, $context, $status);
    }
}
