<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Desktop\DesktopJobResultNotifier;
use App\Service\Desktop\DesktopJobStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * Requeues (or fails) desktop jobs whose lease expired because the paired
 * computer went to sleep, lost its network, or crashed mid-run. Without this a
 * leased job would sit forever and the web "waiting" card never resolves.
 *
 * A job under its attempt budget goes back to `queued` (the next check-in leases
 * it again); a job that exhausted its attempts is failed with `timeout`.
 *
 * It reaps every job, whoever owns it: Synaplan Desktop can be on for a user or
 * a group while the global switch is off, and a job leased before its owner lost
 * the feature still needs its chat to stop waiting. With no device paired there
 * are no jobs, so the run does nothing (C8).
 *
 * Intended to run as a cron job (e.g. every minute). The cluster-wide lock makes
 * it safe to schedule on every node — only one run executes at a time.
 *
 *   * * * * * cd /path/to/synaplan && docker compose exec -T backend \
 *       php bin/console app:desktop:reap-jobs >> /var/log/synaplan-desktop-reaper.log 2>&1
 */
#[AsCommand(
    name: 'app:desktop:reap-jobs',
    description: 'Requeue or fail desktop jobs whose device lease expired'
)]
final class ReapDesktopJobsCommand extends Command
{
    public function __construct(
        private readonly DesktopJobStore $jobStore,
        private readonly LockFactory $lockFactory,
        private readonly DesktopJobResultNotifier $resultNotifier,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // Outlasts the scheduler's 300 s cap plus its 30 s kill grace, so runs on two
        // nodes never overlap.
        $lock = $this->lockFactory->createLock('desktop-job-reaper', 600);
        if (!$lock->acquire()) {
            $io->note('Previous desktop reaper run is still active. Skipping.');

            return Command::SUCCESS;
        }

        try {
            $result = $this->jobStore->requeueExpiredLeases();
            $requeued = $result['requeued'];
            $failed = $result['failed'];
            foreach ($result['failedJobs'] as $job) {
                $this->resultNotifier->notify($job);
            }

            if ($requeued > 0 || $failed > 0) {
                $io->success(sprintf('Requeued %d and failed %d expired desktop job(s).', $requeued, $failed));
            } else {
                $io->writeln('No expired desktop job leases to reap.');
            }
        } finally {
            $lock->release();
        }

        return Command::SUCCESS;
    }
}
