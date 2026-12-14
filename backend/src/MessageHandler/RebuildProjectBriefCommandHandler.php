<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\RebuildProjectBriefCommand;
use App\Service\Project\Brief\ProjectBriefUpdater;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RebuildProjectBriefCommandHandler
{
    public function __construct(private ProjectBriefUpdater $updater)
    {
    }

    public function __invoke(RebuildProjectBriefCommand $command): void
    {
        $this->updater->rebuild($command->projectId, $command->userId);
    }
}
