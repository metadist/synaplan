<?php

declare(strict_types=1);

namespace App\Service\Hub;

/**
 * The service cannot be relayed through the hub (see {@see HubServices}).
 */
final class HubServiceNotShareableException extends \RuntimeException
{
    public function __construct(string $kind, int $id, public readonly string $reason)
    {
        parent::__construct(sprintf('The %s service %d cannot be shared through the hub (%s).', $kind, $id, $reason));
    }
}
