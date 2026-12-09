<?php

declare(strict_types=1);

namespace App\Service\SmartSearch\Provider;

use App\Repository\SearchIndexRepository;
use App\Service\SmartSearch\Index\SearchDocument;
use App\Service\SmartSearch\Index\SearchIndexer;
use App\Service\SmartSearch\SearchHit;
use App\Service\SmartSearch\SearchRequest;
use App\Service\SmartSearch\SharedItems;
use App\Service\SmartSearch\SnippetBuilder;

/**
 * Finds the other people's rows a search may read (items shared with the
 * user stay in their owner's rows) and turns index rows into hits. Every row
 * is re-read from its source, which is both the permission check and the
 * guard against stale rows.
 *
 * @phpstan-import-type IndexRow from SearchIndexRepository
 */
final readonly class IndexHitResolver
{
    public function __construct(
        private SearchIndexer $indexer,
    ) {
    }

    /**
     * Kinds of the user's own rows that are requested and switched on.
     *
     * @return list<string>
     */
    public function searchableKinds(SearchRequest $request): array
    {
        return $this->enabledKinds($request->userId(), $request->kinds);
    }

    /**
     * Other people's rows the user may also search, and their owners.
     *
     * @param list<string> $kinds the kinds the search asked for
     */
    public function sharedItems(int $userId, array $kinds): SharedItems
    {
        $refs = [];
        $ownerIds = [];
        foreach ($this->enabledKinds($userId, $kinds) as $kind) {
            foreach ($this->indexer->source($kind)?->sharedRefIds($userId) ?? [] as $ownerId => $refIds) {
                $refs[$kind] = array_merge($refs[$kind] ?? [], $refIds);
                $ownerIds[] = $ownerId;
            }
        }

        return new SharedItems($refs, array_values(array_unique($ownerIds)));
    }

    /**
     * @param list<IndexRow> $rows
     *
     * @return list<SearchHit>
     */
    public function toHits(SearchRequest $request, array $rows, string $matchedBy): array
    {
        $userId = $request->userId();
        $refsByKind = [];
        foreach ($rows as $row) {
            $refsByKind[$row['kind']][] = $row['refId'];
        }
        $resolved = [];
        foreach ($refsByKind as $kind => $refIds) {
            $source = $this->indexer->source($kind);
            $resolved[$kind] = null === $source ? [] : $source->resolve($userId, $refIds);
        }

        $hits = [];
        foreach ($rows as $row) {
            $item = $resolved[$row['kind']][$row['refId']] ?? null;
            if (null === $item) {
                continue;
            }
            $hits[] = new SearchHit(
                kind: $row['kind'],
                refId: $row['refId'],
                title: '' !== $item->title ? $item->title : $row['title'],
                route: $item->route,
                matchedBy: $matchedBy,
                subtitle: $item->subtitle,
                snippet: SnippetBuilder::build(SearchDocument::contentOf($row['title'], $row['body']), $request->fulltext->terms),
                score: $row['score'],
                sharedBy: $item->sharedBy,
            );
            if (count($hits) >= $request->limit) {
                break;
            }
        }

        return $hits;
    }

    /**
     * @param list<string> $kinds
     *
     * @return list<string>
     */
    private function enabledKinds(int $userId, array $kinds): array
    {
        $enabled = [];
        foreach ($this->indexer->sources() as $kind => $source) {
            if (in_array($kind, $kinds, true) && $source->isEnabledFor($userId)) {
                $enabled[] = $kind;
            }
        }

        return $enabled;
    }
}
