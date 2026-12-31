<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Chat\Loop\LeftoverChatRuns;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * Deletes chat runs whose chat is gone, for good. Which ones those are and
 * why no run of an existing chat is among them: {@see LeftoverChatRuns}.
 */
#[AsCommand(
    name: 'app:runs:prune',
    description: 'Delete chat runs older than a day whose chat was deleted'
)]
final class PruneRunsCommand extends Command
{
    /** Bounds what one night can take; the rest follows in the next one. */
    public const MAX_PER_NIGHT = 2000;

    public function __construct(
        private readonly LeftoverChatRuns $leftovers,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the runs that would be deleted, delete nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $mayDelete = $this->leftovers->mayDelete();
        if (!$mayDelete) {
            $io->note('The tables of the chats, messages or runs are less than a day old, as after a restore or an update. Nothing is deleted until they are a day old.');
        }
        if ($input->getOption('dry-run')) {
            $io->writeln(sprintf('Would delete %d chat run(s) whose chat is gone, at most %d per night.', $this->leftovers->count(), self::MAX_PER_NIGHT));

            return Command::SUCCESS;
        }
        if (!$mayDelete) {
            $this->logger->info('Chat runs of deleted chats not pruned, the tables are less than a day old');

            return Command::SUCCESS;
        }

        $lock = $this->lockFactory->createLock('chat-run-prune', 900);
        if (!$lock->acquire()) {
            $io->note('Previous run is still active. Skipping.');

            return Command::SUCCESS;
        }
        try {
            $deleted = $this->leftovers->delete(self::MAX_PER_NIGHT);
        } finally {
            $lock->release();
        }

        $this->logger->info('Chat runs of deleted chats pruned', $deleted);
        $io->writeln(sprintf('Deleted %d chat run(s) whose chat is gone, with %d step(s).', $deleted['runs'], $deleted['steps']));

        return Command::SUCCESS;
    }
}
