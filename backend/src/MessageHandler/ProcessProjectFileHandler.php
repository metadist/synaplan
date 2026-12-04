<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ProcessProjectFile;
use App\Service\Project\File\ProjectFileUnit;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessProjectFileHandler
{
    public function __construct(
        private ProjectFileUnit $unit,
    ) {
    }

    public function __invoke(ProcessProjectFile $message): void
    {
        $this->unit->run($message->projectId, $message->fileId);
    }
}
