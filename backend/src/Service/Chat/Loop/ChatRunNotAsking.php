<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * An answer came for a run that asks nothing: it works, it ended, it waits
 * for something else, or its questions were answered already.
 */
final class ChatRunNotAsking extends \RuntimeException
{
    public function __construct(public readonly string $runId)
    {
        parent::__construct('This question was answered already or is no longer open.');
    }
}
