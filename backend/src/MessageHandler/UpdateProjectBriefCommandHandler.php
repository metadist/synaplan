<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\UpdateProjectBriefCommand;
use App\Service\Project\Brief\ProjectBriefUpdater;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class UpdateProjectBriefCommandHandler
{
    public function __construct(private ProjectBriefUpdater $updater)
    {
    }

    public function __invoke(UpdateProjectBriefCommand $command): void
    {
        $this->updater->afterAnswer($command->chatId, $command->userId);
    }
}
