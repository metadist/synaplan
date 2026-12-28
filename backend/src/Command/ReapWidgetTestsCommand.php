<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\WidgetSession;
use App\Repository\WidgetSessionRepository;
use App\Service\Widget\WidgetTestSessionCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * Deletes widget tests nobody closed: the browser crashed, or the sign-in
 * had run out. Tests from before they were deleted on closing go the same
 * way. The test tab says "after a day at the latest"; {@see self::IDLE_HOURS}
 * leaves the hourly lane room to keep that.
 */
#[AsCommand(
    name: 'app:widget:reap-tests',
    description: 'Delete chat widget tests that were left open for 12 hours'
)]
final class ReapWidgetTestsCommand extends Command
{
    public const IDLE_HOURS = 12;
    public const PAGE_SIZE = 50;

    public function __construct(
        private readonly WidgetSessionRepository $sessions,
        private readonly WidgetTestSessionCleanup $cleanup,
        private readonly EntityManagerInterface $em,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the tests that would be deleted, delete nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        $lock = $this->lockFactory->createLock('widget-test-reaper', 900);
        if (!$lock->acquire()) {
            $io->note('Previous run is still active. Skipping.');

            return Command::SUCCESS;
        }

        try {
            [$deleted, $failed] = $this->sweep(time() - self::IDLE_HOURS * 3600, $dryRun);
        } finally {
            $lock->release();
        }

        $this->logger->info('Widget test reaper finished', ['dry_run' => $dryRun, 'deleted' => $deleted, 'failed' => $failed]);
        $io->writeln(sprintf(
            '%s %d widget test(s) idle for %d hours; %d failed.',
            $dryRun ? 'Would delete' : 'Deleted',
            $deleted,
            self::IDLE_HOURS,
            $failed,
        ));

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Pages by id, so a test that cannot be deleted does not hide later ones.
     *
     * @return array{int, int} deleted, failed
     */
    private function sweep(int $idleSince, bool $dryRun): array
    {
        $deleted = 0;
        $failed = 0;
        $afterId = 0;
        do {
            $page = $this->sessions->idleTestsAfter($afterId, $idleSince, self::PAGE_SIZE);
            foreach ($page as $id => $sessionId) {
                $afterId = $id;
                if (!WidgetSession::isTestId($sessionId)) {
                    // `Test_…`: the database ignores case, a test's id does not.
                    continue;
                }
                if ($dryRun || $this->reap($id)) {
                    ++$deleted;
                    continue;
                }
                ++$failed;
                if (!$this->em->isOpen()) {
                    // A failed write closes the entity manager; the next run goes on.
                    return [$deleted, $failed];
                }
            }
        } while (self::PAGE_SIZE === \count($page));

        return [$deleted, $failed];
    }

    /**
     * @return bool false when the deletion failed; a test that is gone by now counts as deleted
     */
    private function reap(int $id): bool
    {
        try {
            $session = $this->sessions->find($id);
            if ($session instanceof WidgetSession && $session->isTest()) {
                $this->cleanup->remove($session);
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Widget test reaper: deletion failed', ['session' => $id, 'error' => $e->getMessage()]);

            return false;
        } finally {
            $this->em->clear();
        }
    }
}
