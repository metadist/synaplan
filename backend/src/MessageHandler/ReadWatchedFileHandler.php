<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ReadWatchedFile;
use App\Service\CloudWatch\WatchedFileReading;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ReadWatchedFileHandler
{
    public function __construct(private WatchedFileReading $reading)
    {
    }

    public function __invoke(ReadWatchedFile $message): void
    {
        $this->reading->read($message->itemId, time(), $message->attempt);
    }
}
