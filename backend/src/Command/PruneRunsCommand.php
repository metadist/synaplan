<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Chat\Erasure\ChatLeftovers;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * Deletes what is left of chats that are gone, for good. What that is and why
 * nothing of an existing chat is among it: {@see ChatLeftovers}. The command
 * began with the chat runs and is called after them.
 */
#[AsCommand(
    name: 'app:runs:prune',
    description: 'Delete what is left of deleted chats and older than a day: runs, approvals, desktop jobs, digests, summaries, widget sessions'
)]
final class PruneRunsCommand extends Command
{
    /** Bounds what one night can take of each kind; the rest follows in the next one. */
    public const MAX_PER_NIGHT = 2000;

    private const KINDS = [
        ChatLeftovers::RUNS => 'chat runs',
        ChatLeftovers::STEPS => 'steps of these runs',
        ChatLeftovers::APPROVALS => 'approvals, emptied',
        ChatLeftovers::JOBS => 'desktop jobs',
        ChatLeftovers::SUMMARIES => 'conversation summaries',
        ChatLeftovers::SESSIONS => 'widget sessions, emptied',
        ChatLeftovers::DIGESTS => 'message digests',
    ];

    public function __construct(
        private readonly ChatLeftovers $leftovers,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count what would be deleted, delete nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $mayDelete = $this->leftovers->mayDelete();
        if (!$mayDelete) {
            $io->note('The tables of the chats, messages or runs are less than a day old, as after a restore or an update. Nothing is deleted until they are a day old.');
        }
        if ($input->getOption('dry-run')) {
            $io->writeln(sprintf('Would delete what is left of deleted chats, about %d of each kind per night:', self::MAX_PER_NIGHT));
            $io->listing(self::lines($this->leftovers->count()));

            return Command::SUCCESS;
        }
        if (!$mayDelete) {
            $this->logger->info('Leftovers of deleted chats not pruned, the tables are less than a day old');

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

        $this->logger->info('Leftovers of deleted chats pruned', $deleted);
        $io->writeln('Deleted what was left of deleted chats:');
        $io->listing(self::lines($deleted));

        return \in_array(null, $deleted, true) ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @param array<string, int|null> $counts by kind, null for one that failed
     *
     * @return list<string>
     */
    private static function lines(array $counts): array
    {
        return array_map(static fn (string $kind, ?int $count): string => self::KINDS[$kind].': '.($count ?? 'failed, see the log'), array_keys($counts), array_values($counts));
    }
}
