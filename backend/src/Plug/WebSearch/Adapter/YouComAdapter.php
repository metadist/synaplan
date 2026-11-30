<?php

declare(strict_types=1);

namespace App\Plug\WebSearch\Adapter;

use App\Plug\PlugDescriptor;
use App\Plug\PlugHealth;
use App\Plug\WebSearch\Client\YouComClient;
use App\Plug\WebSearch\SearchResult;
use App\Plug\WebSearch\SearchResultSet;
use App\Plug\WebSearch\WebSearchCapabilities;
use App\Plug\WebSearch\WebSearchLiveProbeInterface;
use App\Plug\WebSearch\WebSearchOptionMapper;
use App\Plug\WebSearch\WebSearchProbe;
use App\Plug\WebSearch\WebSearchProviderInterface;
use App\Plug\WebSearch\WebSearchQuery;

/**
 * Optional You.com adapter. Health is available without a key (public keyless
 * search). A stored YDC_API_KEY switches the client to the keyed endpoint.
 *
 * @internal
 */
final readonly class YouComAdapter implements WebSearchProviderInterface, WebSearchLiveProbeInterface
{
    public function __construct(
        private YouComClient $client,
    ) {
    }

    public function key(): string
    {
        return 'you';
    }

    public function descriptor(): PlugDescriptor
    {
        return new PlugDescriptor(
            'you',
            'You.com',
            'https://you.com/docs/api-reference/search/v1-search',
            ['YDC_API_KEY'],
            'US cloud',
        );
    }

    public function capabilities(): WebSearchCapabilities
    {
        return WebSearchCapabilities::youcom();
    }

    public function search(WebSearchQuery $query): SearchResultSet
    {
        $payload = $this->client->search($query->query, WebSearchOptionMapper::count($query->options));
        $rows = self::rows($payload);
        $results = [];
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $url = self::stringAt($row, ['url', 'link']);
            if ('' === $url) {
                continue;
            }
            $description = self::stringAt($row, ['description', 'snippet', 'content', 'text']);
            if ('' === $description && isset($row['snippets']) && \is_array($row['snippets'])) {
                $parts = [];
                foreach ($row['snippets'] as $snippet) {
                    if (\is_string($snippet) && '' !== trim($snippet)) {
                        $parts[] = $snippet;
                    }
                }
                $description = implode(' ', $parts);
            }
            $results[] = new SearchResult(
                title: self::stringAt($row, ['title', 'name']),
                url: $url,
                description: $description,
            );
        }

        return SearchResultSet::fromResults($query->query, $results, [
            'provider' => $this->key(),
            'total' => count($results),
            'keyed' => $this->client->hasKey(),
        ]);
    }

    public function health(): PlugHealth
    {
        return PlugHealth::available();
    }

    public function probe(): PlugHealth
    {
        return WebSearchProbe::run(
            true,
            'You.com search is not reachable',
            $this->client->probe(...),
        );
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<mixed>
     */
    private static function rows(array $payload): array
    {
        $results = $payload['results'] ?? null;
        if (\is_array($results) && isset($results['web']) && \is_array($results['web'])) {
            return array_values($results['web']);
        }
        if (isset($results[0])) {
            return array_values($results);
        }
        if (isset($payload['web']) && \is_array($payload['web'])) {
            return array_values($payload['web']);
        }

        return [];
    }

    /**
     * @param array<mixed> $row
     * @param list<string> $keys
     */
    private static function stringAt(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && \is_string($row[$key]) && '' !== trim($row[$key])) {
                return $row[$key];
            }
        }

        return '';
    }
}
