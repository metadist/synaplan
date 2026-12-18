<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Compute\ComputeWorkspaceExpirer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * Expires idle file-work workspaces (CS29): warns the owner once, then
 * deletes the sidecar folder after the grace period.
 *
 * The scheduler runs it once a day (ScheduledJobs, daily lane). The
 * cluster-wide lock outlasts the scheduler's time limit, so a manual run
 * never overlaps it. Exits immediately (idle, not broken) when no compute
 * sidecar is wired; a workspace whose owner has file work or workspaces
 * switched off is left alone.
 */
#[AsCommand(
    name: 'app:compute:expire-workspaces',
    description: 'Warn owners of idle workspaces, delete past-grace folders'
)]
final class ComputeExpireWorkspacesCommand extends Command
{
    /** Longer than the daily lane's time limit (3600 s) plus its kill grace. */
    private const LOCK_TTL_SECONDS = 3900;

    public function __construct(
        private readonly ComputeWorkspaceExpirer $expirer,
        private readonly LockFactory $lockFactory,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $lock = $this->lockFactory->createLock('compute-workspace-expirer', self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            $io->note('Previous expirer run is still active. Skipping.');

            return Command::SUCCESS;
        }

        try {
            $result = $this->expirer->expire();
            if ($result['notified'] > 0 || $result['deleted'] > 0) {
                $io->success(sprintf(
                    'Notified %d owner(s), deleted %d workspace(s), skipped %d.',
                    $result['notified'],
                    $result['deleted'],
                    $result['skipped']
                ));
            } else {
                $io->writeln('No idle workspaces to expire.');
            }
        } finally {
            $lock->release();
        }

        return Command::SUCCESS;
    }
}
