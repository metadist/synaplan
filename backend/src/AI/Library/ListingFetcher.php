<?php

declare(strict_types=1);

namespace App\AI\Library;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * GETs one JSON list from a source. Every failure becomes a
 * {@see ModelSourceUnavailableException} whose message names the host and
 * the reason; the key is sent as a bearer header and never logged.
 */
final readonly class ListingFetcher
{
    /** Seconds without a byte before the read fails. */
    private const TIMEOUT_SECONDS = 15;

    /**
     * Seconds for the whole read. The shared client sets no limit, and a
     * trickling answer would otherwise hold the listing cache's lock.
     */
    private const MAX_DURATION_SECONDS = 30;

    public function __construct(
        private HttpClientInterface $httpClient,
    ) {
    }

    /**
     * The objects under `data`. An empty list is a failed read too: no
     * consolidator lists nothing, the decoded body cannot tell `{}` from
     * `[]`, and an empty listing must never withdraw what people added
     * (rule C7).
     *
     * @return list<array<string, mixed>>
     */
    public function getList(string $url, ?string $bearer = null): array
    {
        $data = $this->getJson($url, $bearer)['data'] ?? null;
        if (!is_array($data) || !array_is_list($data)) {
            throw new ModelSourceUnavailableException(sprintf('%s answered without a model list', self::host($url)));
        }

        if ([] === $data) {
            throw new ModelSourceUnavailableException(sprintf('%s answered an empty list', self::host($url)));
        }

        $rows = array_values(array_filter($data, 'is_array'));
        if ([] === $rows) {
            throw ModelSourceUnavailableException::noUsableRows(self::host($url), count($data));
        }

        return $rows;
    }

    /**
     * @return array<mixed>
     */
    public function getJson(string $url, ?string $bearer = null): array
    {
        $options = [
            'timeout' => self::TIMEOUT_SECONDS,
            'max_duration' => self::MAX_DURATION_SECONDS,
            // The lists live at fixed addresses; a redirect is not followed.
            'max_redirects' => 0,
            'headers' => ['Accept' => 'application/json'],
        ];
        if (null !== $bearer && '' !== $bearer) {
            $options['auth_bearer'] = $bearer;
        }

        try {
            $response = $this->httpClient->request('GET', $url, $options);
            $status = $response->getStatusCode();
            if ($status >= 300) {
                $response->cancel();

                throw new ModelSourceUnavailableException(sprintf('%s answered HTTP %d', self::host($url), $status));
            }

            return $response->toArray(false);
        } catch (ExceptionInterface $e) {
            throw new ModelSourceUnavailableException(sprintf('%s could not be read: %s', self::host($url), $e->getMessage()), 0, $e);
        }
    }

    private static function host(string $url): string
    {
        return (string) (parse_url($url, PHP_URL_HOST) ?: $url);
    }
}
