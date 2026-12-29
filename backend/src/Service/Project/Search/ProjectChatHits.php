<?php

declare(strict_types=1);

namespace App\Service\Project\Search;

use App\Entity\Message;

/**
 * One page of the messages a search found.
 */
final readonly class ProjectChatHits
{
    /**
     * @param list<array{message: Message, text: string}> $hits  with the text a person sees of each
     * @param list<string>                                $words the words that occur, the most telling first
     * @param int|null                                    $next  where the next page starts; null after the last one
     */
    public function __construct(
        public array $hits,
        public array $words,
        public ?int $next,
    ) {
    }
}
