<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

/** Another worker takes this run further right now. It takes up what was answered meanwhile. */
final class SavedTaskRunBusyException extends \RuntimeException
{
    public function __construct(int $runId)
    {
        parent::__construct(sprintf('Saved task run %d is being continued', $runId));
    }
}
