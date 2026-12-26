<?php

declare(strict_types=1);

namespace App\Service\Embedding\Exception;

use App\Entity\RevectorizeRun;

/**
 * A switch of the embedding model that was not started, with the answer
 * the admin gets for it.
 */
final class EmbeddingSwitchRefusedException extends \DomainException
{
    /**
     * @param int                  $status    the HTTP status of the answer
     * @param array<string, mixed> $body      the answer
     * @param RevectorizeRun|null  $activeRun the run that is in the way, when one is
     */
    public function __construct(
        public readonly int $status,
        public readonly array $body,
        public readonly ?RevectorizeRun $activeRun = null,
    ) {
        parent::__construct((string) ($body['message'] ?? $body['error'] ?? 'Embedding switch refused'));
    }
}
