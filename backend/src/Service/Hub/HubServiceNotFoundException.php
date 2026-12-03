<?php

declare(strict_types=1);

namespace App\Service\Hub;

/**
 * The service is not one of the person's own, or does not exist.
 */
final class HubServiceNotFoundException extends \RuntimeException
{
    public function __construct(string $kind, int $id)
    {
        parent::__construct(sprintf('There is no %s service %d of yours to share.', $kind, $id));
    }
}
