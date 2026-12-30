<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\IndexFileChunks;
use App\Service\File\Index\IndexStep;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class IndexFileChunksHandler
{
    public function __construct(private IndexStep $step)
    {
    }

    public function __invoke(IndexFileChunks $message): void
    {
        $this->step->run($message->userId, $message->fileId, $message->token, $message->step);
    }
}
