<?php

declare(strict_types=1);

namespace App\Service\SmartSearch;

use App\Repository\SearchIndexRepository;

/**
 * Other people's items a search also reads, looked up once per search: the
 * ref ids per kind, and the owners whose index rows hold them.
 *
 * @phpstan-import-type SharedRefs from SearchIndexRepository
 */
final readonly class SharedItems
{
    /**
     * @param SharedRefs $refs
     * @param list<int>  $ownerIds
     */
    public function __construct(
        public array $refs = [],
        public array $ownerIds = [],
    ) {
    }
}
