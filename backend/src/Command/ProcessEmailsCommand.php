<?php

namespace App\Command;

use App\Service\Email\InboundEmailService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:process-emails',
    description: 'Process incoming emails from the IMAP smart mailbox (or Mailhog in dev) and forward them to the email webhook'
)]
class ProcessEmailsCommand extends Command
{
    public function __construct(
        private InboundEmailService $inboundEmailService,
        private LoggerInterface $logger,
        private string $appUrl,
        private LockFactory $lockFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('watch', 'w', InputOption::VALUE_NONE, 'Watch for new emails continuously')
            ->addOption('interval', 'i', InputOption::VALUE_REQUIRED, 'Check interval in seconds (for watch mode)', 10)
            ->addOption('keep', 'k', InputOption::VALUE_NONE, 'Keep emails in Mailhog after processing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // One node fetches the mailbox. The TTL outlasts the scheduler's 300 s cap
        // plus its 30 s kill grace, so a slow run never overlaps the next one.
        $lock = $this->lockFactory->createLock('inbound-smart-mailbox', 600);
        if (!$lock->acquire()) {
            $message = 'Previous inbound smart mailbox process is still running. Skipping this run to prevent overlap.';
            $io->warning($message);
            $this->logger->info($message);

            return Command::SUCCESS;
        }

        $watch = $input->getOption('watch');
        $interval = (int) $input->getOption('interval');
        $deleteAfter = !$input->getOption('keep');

        // Use internal URL for webhook calls from within the container
        // If APP_URL is localhost:8000, use backend service name instead
        $webhookUrl = rtrim($this->appUrl, '/').'/api/v1/webhooks/email';
        if (str_starts_with($webhookUrl, 'http://localhost:8000')) {
            // Replace localhost with backend service name for internal calls
            $webhookUrl = 'http://backend'.substr($webhookUrl, strlen('http://localhost:8000'));
        }

        try {
            $io->title('Email Processing Service');
            $io->info("Webhook URL: {$webhookUrl}");
            $io->info('Delete after processing: '.($deleteAfter ? 'Yes' : 'No'));

            if ($watch) {
                $io->note("Watch mode enabled. Checking every {$interval} seconds. Press CTRL+C to stop.");

                while (true) {
                    $this->processEmails($io, $webhookUrl, $deleteAfter);
                    sleep($interval);
                }
            }

            $this->processEmails($io, $webhookUrl, $deleteAfter);
        } finally {
            $lock->release();
        }

        return Command::SUCCESS;
    }

    private function processEmails(SymfonyStyle $io, string $webhookUrl, bool $deleteAfter): void
    {
        $io->text('['.date('Y-m-d H:i:s').'] Checking for new emails...');

        try {
            $results = $this->inboundEmailService->processMailhogEmails($webhookUrl, $deleteAfter);

            if (0 === $results['total']) {
                // A connection or settings error stops the run before any email is fetched.
                foreach ($results['errors'] as $error) {
                    $io->error(is_array($error) ? $error['error'] : $error);
                }
                if ([] === $results['errors']) {
                    $io->text('No emails found.');
                }

                return;
            }

            $io->success(sprintf(
                'Processed %d/%d emails successfully',
                $results['processed'],
                $results['total']
            ));

            if (($results['refused'] ?? 0) > 0) {
                $io->note(sprintf('%d emails left unanswered (unconfirmed sender or automatic mail)', $results['refused']));
            }

            if (($results['unverified'] ?? 0) > 0) {
                $found = $results['authserv_ids_found'] ?? [];
                $io->warning(sprintf(
                    '%d emails carried no Authentication-Results header from the trusted mail server. Server IDs found: %s. Set SMART_MAILBOX_TRUSTED_AUTHSERV_ID to the ID your receiving mail server writes; a sender can add any header, so confirm the ID in the raw source first (see docs/EMAIL.md).',
                    $results['unverified'],
                    [] === $found ? 'none' : implode(', ', $found),
                ));
            }

            if ($results['failed'] > 0) {
                $io->warning(sprintf('%d emails failed to process', $results['failed']));
                foreach ($results['errors'] as $error) {
                    $io->text("  - {$error['email']}: {$error['error']}");
                }
            }
        } catch (\Exception $e) {
            $io->error('Failed to process emails: '.$e->getMessage());
            $this->logger->error('Email processing command failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }
}
