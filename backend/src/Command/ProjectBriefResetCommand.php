<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Project;
use App\Repository\ProjectBriefRepository;
use App\Repository\ProjectRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Empties the brief the AI keeps about one project, when it holds
 * something wrong. The next answers in the project write it again. The
 * brief itself is never printed.
 */
#[AsCommand(name: 'app:project:brief-reset', description: 'Empty the brief the AI keeps about one project')]
final class ProjectBriefResetCommand extends Command
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly ProjectBriefRepository $briefs,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('project', InputArgument::REQUIRED, 'UUID of the project, as in its address in the app');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $uuid = $input->getArgument('project');
        $project = \is_string($uuid) ? $this->projects->findOneBy(['uuid' => $uuid]) : null;
        if (!$project instanceof Project) {
            $io->error('No project with this UUID.');

            return Command::FAILURE;
        }
        $projectId = (int) $project->getId();
        if (null === $this->briefs->current($projectId)) {
            $io->success('The project has no brief.');

            return Command::SUCCESS;
        }
        $this->briefs->replaceAll($projectId, '', $this->clock->now()->getTimestamp());
        $io->success('The brief of the project is empty now.');

        return Command::SUCCESS;
    }
}
