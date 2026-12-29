<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/** The person stopped the run while its model was writing. */
final class ChatRunStopped extends \RuntimeException
{
    /**
     * @param int $costMicro what the call was charged until then
     * @param int $tokens    the tokens it was charged for
     */
    public function __construct(public readonly int $costMicro, public readonly int $tokens, \Throwable $previous)
    {
        parent::__construct('The run was stopped during its model call.', 0, $previous);
    }
}
