<?php

declare(strict_types=1);

namespace App\Plug\WebSearch\Client;

use App\Plug\PlugConfigService;
use App\Plug\PlugKeyStore;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Keyless GET https://api.you.com/v1/agents/search, or keyed POST https://ydc-index.io/v1/search.
 */
final readonly class YouComClient
{
    private const KEYLESS_ENDPOINT = 'https://api.you.com/v1/agents/search';
    private const KEYED_ENDPOINT = 'https://ydc-index.io/v1/search';
    private const USER_AGENT = 'youdotcom-integration/metadist-synaplan';
    private const MAX_COUNT = 50;

    public function __construct(
        private HttpClientInterface $httpClient,
        private PlugKeyStore $keys,
        private PlugConfigService $plugConfig,
    ) {
    }

    public function hasKey(): bool
    {
        $key = $this->keys->getKey('you');

        return null !== $key && '' !== $key;
    }

    /**
     * @return array<string, mixed>
     */
    public function search(string $query, int $count): array
    {
        $count = max(1, min(self::MAX_COUNT, $count));
        $timeout = $this->plugConfig->webSearchTimeoutMs() / 1000;
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => self::USER_AGENT,
        ];

        if ($this->hasKey()) {
            $response = $this->httpClient->request('POST', self::KEYED_ENDPOINT, [
                'timeout' => $timeout,
                'headers' => $headers + [
                    'Content-Type' => 'application/json',
                    'X-API-Key' => (string) $this->keys->getKey('you'),
                ],
                'json' => [
                    'query' => $query,
                    'count' => $count,
                ],
            ]);
        } else {
            $response = $this->httpClient->request('GET', self::KEYLESS_ENDPOINT, [
                'timeout' => $timeout,
                'headers' => $headers,
                'query' => [
                    'query' => $query,
                    'count' => $count,
                ],
            ]);
        }

        $status = $response->getStatusCode();
        if (429 === $status) {
            throw new \RuntimeException($this->hasKey() ? 'You.com rate limit for the stored API key was reached. Try again in a moment.' : 'You.com free search quota was reached (about 100 requests per day). Try again later, or add a YDC_API_KEY for a higher limit.');
        }
        if ($status >= 400) {
            throw new \RuntimeException('You.com search returned HTTP '.$status);
        }

        return $response->toArray(false);
    }

    public function probe(): void
    {
        $this->search('synaplan', 1);
    }
}
