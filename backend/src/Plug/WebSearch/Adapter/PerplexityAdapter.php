<?php

declare(strict_types=1);

namespace App\Plug\WebSearch\Adapter;

use App\Plug\PlugDescriptor;
use App\Plug\PlugHealth;
use App\Plug\WebSearch\Client\PerplexitySearchClient;
use App\Plug\WebSearch\SearchResult;
use App\Plug\WebSearch\SearchResultSet;
use App\Plug\WebSearch\WebSearchCapabilities;
use App\Plug\WebSearch\WebSearchLiveProbeInterface;
use App\Plug\WebSearch\WebSearchOptionMapper;
use App\Plug\WebSearch\WebSearchProbe;
use App\Plug\WebSearch\WebSearchProviderInterface;
use App\Plug\WebSearch\WebSearchQuery;

/**
 * Perplexity Search API.
 *
 * @internal
 */
final readonly class PerplexityAdapter implements WebSearchProviderInterface, WebSearchLiveProbeInterface
{
    public function __construct(
        private PerplexitySearchClient $client,
    ) {
    }

    public function key(): string
    {
        return 'perplexity';
    }

    public function descriptor(): PlugDescriptor
    {
        return new PlugDescriptor(
            'perplexity',
            'Perplexity',
            'https://docs.perplexity.ai/guides/search-quickstart',
            ['PERPLEXITY_API_KEY'],
            'US cloud',
        );
    }

    public function capabilities(): WebSearchCapabilities
    {
        return WebSearchCapabilities::perplexity();
    }

    public function search(WebSearchQuery $query): SearchResultSet
    {
        $body = [
            'query' => $query->query,
            'max_results' => WebSearchOptionMapper::count($query->options),
        ];
        $range = WebSearchOptionMapper::timeRange(WebSearchOptionMapper::freshness($query->options));
        if (null !== $range) {
            $body['search_recency_filter'] = $range;
        }

        $payload = $this->client->search($body);
        $results = [];
        foreach ($payload['results'] ?? [] as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $url = \is_string($row['url'] ?? null) ? $row['url'] : '';
            if ('' === $url) {
                continue;
            }
            $snippet = $row['snippet'] ?? $row['description'] ?? '';
            $published = $row['date'] ?? $row['publishedAt'] ?? null;
            $results[] = new SearchResult(
                title: \is_string($row['title'] ?? null) ? $row['title'] : '',
                url: $url,
                description: \is_string($snippet) ? $snippet : '',
                publishedAt: \is_string($published) ? $published : null,
            );
        }

        return SearchResultSet::fromResults($query->query, $results, [
            'provider' => $this->key(),
            'total' => count($results),
        ]);
    }

    public function health(): PlugHealth
    {
        return $this->client->hasKey()
            ? PlugHealth::available()
            : PlugHealth::unavailable('Perplexity API key is not configured');
    }

    public function probe(): PlugHealth
    {
        return WebSearchProbe::run(
            $this->client->hasKey(),
            'Perplexity API key is not configured',
            $this->client->probe(...),
        );
    }
}
