<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\RunTaskOnWatchedFile;
use App\Service\CloudWatch\WatchedFileRun;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RunTaskOnWatchedFileHandler
{
    public function __construct(private WatchedFileRun $run)
    {
    }

    public function __invoke(RunTaskOnWatchedFile $message): void
    {
        $this->run->run($message->itemId, time(), $message->attempt);
    }
}
