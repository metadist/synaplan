<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\CloudWatch\TaskFile;
use App\Service\CloudWatch\WatchLocks;
use App\Service\CloudWatch\WatchPromoter;
use App\Service\CloudWatch\WatchRecovery;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Hands every watched file that has settled to the worker. A file that has been
 * "running" for 30 minutes did not finish: it is tried once more where that is
 * safe, and otherwise ends, so the watch does not stay on it.
 */
#[AsCommand(name: 'app:cloud-watches:sweep', description: 'Hand settled files of cloud watches to the worker, and take up those running for more than 30 minutes')]
final class SweepCloudWatchesCommand extends Command
{
    public const STUCK_SECONDS = 1800;

    public function __construct(
        private readonly WatchPromoter $promoter,
        private readonly WatchRecovery $recovery,
        private readonly TaskFile $files,
        private readonly WatchLocks $locks,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lock = $this->locks->ofSweep();
        if (!$lock->acquire()) {
            $output->writeln('Another sweep is running.');

            return Command::SUCCESS;
        }
        try {
            $handedOn = $this->promoter->promote(time());
            $stuck = $this->recovery->recover(time() - self::STUCK_SECONDS);
            $this->files->holdForWaiting(time());
        } finally {
            $lock->release();
        }
        $output->writeln(sprintf('Handed on %d settled watch item(s). Of the stuck ones, %d are tried again and %d ended.', $handedOn, $stuck['again'], $stuck['ended']));

        return Command::SUCCESS;
    }
}
