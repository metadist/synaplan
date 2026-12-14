<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Api\GatewayErrorMapper;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The correlation id of the current request, for error messages a client
 * may quote to support. Read it before a streamed response starts: the
 * request stack is empty once the stream callback runs.
 */
trait ReadsRequestId
{
    private function currentRequestId(): ?string
    {
        if (!isset($this->container) || !$this->container->has('request_stack')) {
            return null;
        }
        $stack = $this->container->get('request_stack');

        return $stack instanceof RequestStack ? GatewayErrorMapper::requestId($stack->getCurrentRequest()) : null;
    }
}
