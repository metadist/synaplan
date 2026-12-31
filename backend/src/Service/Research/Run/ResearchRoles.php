<?php

declare(strict_types=1);

namespace App\Service\Research\Run;

final readonly class ResearchRoles
{
    /**
     * @param list<array{code: string, role: string, tokens: int|null}> $disclosures
     * @param int|null                                                  $checkerWindow the checker's context window in tokens, null when the catalog names none
     */
    public function __construct(
        public int $sorter,
        public int $reader,
        public int $lead,
        public int $writer,
        public int $checker,
        public bool $checkerSameFamily,
        public array $disclosures,
        public ?int $checkerWindow = null,
    ) {
    }
}
