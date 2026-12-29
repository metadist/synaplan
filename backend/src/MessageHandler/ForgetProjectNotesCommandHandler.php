<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ForgetProjectNotesCommand;
use App\Service\Project\Brief\ProjectBriefUpdater;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ForgetProjectNotesCommandHandler
{
    public function __construct(private ProjectBriefUpdater $updater)
    {
    }

    public function __invoke(ForgetProjectNotesCommand $command): void
    {
        $this->updater->forgetNotes($command->projectId, $command->userId, $command->logId);
    }
}
