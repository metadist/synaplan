<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Billing\Reload\AutoReloadSweep;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * Reloads the budget of every account that is due for its automatic reload.
 *
 * Runs in the scheduler's tick lane, once a minute. It asks
 * {@see AutoReloadSweep} for each account that switched the automatic
 * reload on; the rules of a reload are all there and in
 * {@see \App\Service\Billing\Reload\AutoReload}. With the operator's
 * switch off (`BILLING.AUTO_RELOAD`), or without the budget gate, it reads
 * no account and ends at once.
 *
 * One run at a time. A run starts no new check after {@see RUN_SECONDS},
 * and none after the scheduler asked it to stop (SIGTERM, which it sends
 * when the job's time is up and when the container stops): the check that
 * runs is finished, and the next run starts with the first account again.
 * So a check has the three minutes between {@see RUN_SECONDS} and the
 * job's time limit, and the half minute the scheduler waits after its
 * signal. A check the process is killed in leaves its reload open; the
 * person finds it on the billing page, as after any charge without an
 * answer.
 */
#[AsCommand(
    name: 'app:reloads:sweep',
    description: 'Start the automatic budget reload of every account whose budget ran low'
)]
final class SweepAutoReloadsCommand extends Command
{
    /** How long one run starts checks. The scheduler asks the job to stop after 300 seconds. */
    public const RUN_SECONDS = 120;

    private const LOCK_SECONDS = 300;

    /** The scheduler asked the run to stop: the check in flight is the last. */
    private bool $stopAsked = false;

    public function __construct(
        private readonly AutoReloadSweep $sweep,
        private readonly EntityManagerInterface $em,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        // Without the extension there is no signal to wait for, and the run ends when the process does.
        return SignalRegistry::isSupported() ? [\SIGTERM, \SIGINT] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopAsked = true;

        // False keeps the process alive, so the charge in flight gets its answer.
        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->sweep->isOn()) {
            $io->writeln('Automatic reloads are off on this install. Nothing to check.');

            return Command::SUCCESS;
        }

        $lock = $this->lockFactory->createLock('auto-reload-sweep', self::LOCK_SECONDS);
        if (!$lock->acquire()) {
            $io->note('Previous run is still active. Skipping.');

            return Command::SUCCESS;
        }
        try {
            [$checked, $started, $finished] = $this->checkAll();
        } finally {
            $lock->release();
        }

        if (!$finished) {
            $this->logger->warning('Automatic reload sweep stopped before the last account', ['checked' => $checked, 'run_seconds' => self::RUN_SECONDS]);
        }
        if ($started > 0) {
            $this->logger->info('Automatic reload sweep started reloads', ['checked' => $checked, 'started' => $started]);
        }
        $io->writeln(sprintf('Checked %d account(s) with the automatic reload on; started %d reload(s).%s', $checked, $started, $finished ? '' : ' Stopped before the last account.'));

        return Command::SUCCESS;
    }

    /**
     * Asks for the check of each account, page by page.
     *
     * @return array{0: int, 1: int, 2: bool} how many accounts were checked, how many reloads were started, and whether the last account was reached
     */
    private function checkAll(): array
    {
        $stopAt = $this->clock->now()->getTimestamp() + self::RUN_SECONDS;
        $checked = 0;
        $started = 0;
        $afterId = 0;
        do {
            $page = $this->sweep->accountsAfter($afterId);
            foreach ($page as $userId) {
                // A check that failed on a write closes the entity manager: the next run starts fresh.
                if ($this->stopAsked || $this->clock->now()->getTimestamp() >= $stopAt || !$this->em->isOpen()) {
                    return [$checked, $started, false];
                }
                $afterId = $userId;
                ++$checked;
                $started += $this->sweep->check($userId) ? 1 : 0;
            }
            // The accounts of a page are not needed again, and the next run reads them fresh.
            if ($this->em->isOpen()) {
                $this->em->clear();
            }
        } while (AutoReloadSweep::PAGE_SIZE === count($page));

        return [$checked, $started, true];
    }
}
