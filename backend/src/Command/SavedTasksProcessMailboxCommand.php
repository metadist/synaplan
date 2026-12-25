<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\InboundEmailHandlerRepository;
use App\Service\SavedTask\MailTaskStarter;
use App\Service\SavedTask\SavedTaskConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:saved-tasks:process-mailbox',
    description: 'Run inbound-email Saved Tasks for one mailbox (does not replace mail handlers)'
)]
final class SavedTasksProcessMailboxCommand extends Command
{
    public function __construct(
        private readonly SavedTaskConfig $config,
        private readonly InboundEmailHandlerRepository $handlers,
        private readonly MailTaskStarter $mailTasks,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('accountId', InputArgument::REQUIRED, 'Inbound email handler id')
            ->addOption('message', 'm', InputOption::VALUE_REQUIRED, 'Message text to run with', 'Look into my connected mailbox and extract meeting requests.')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Envelope From for the filter', '')
            ->addOption('subject', null, InputOption::VALUE_REQUIRED, 'Subject for the filter', '')
            ->addOption('body', null, InputOption::VALUE_REQUIRED, 'Plain body for the filter', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $accountId = (int) $input->getArgument('accountId');
        $handler = $this->handlers->find($accountId);
        if (null === $handler) {
            $io->error('Mailbox was not found');

            return Command::FAILURE;
        }

        $ownerId = $handler->getUserId();
        if (!$this->config->isEnabled($ownerId)) {
            $io->writeln('Saved Tasks are off for this user.');

            return Command::SUCCESS;
        }

        $message = (string) $input->getOption('message');
        $from = (string) $input->getOption('from');
        $subject = (string) $input->getOption('subject');
        $body = (string) $input->getOption('body');
        $hasMailMeta = '' !== $from || '' !== $subject || '' !== $body;
        // A task that refuses to start is logged and skipped; the others still run.
        $ran = $this->mailTasks->start($ownerId, $accountId, $message, $hasMailMeta ? ['from' => $from, 'subject' => $subject, 'body' => $body] : null);

        $io->writeln(sprintf('Ran %d Saved Task(s) for mailbox %d.', $ran, $accountId));

        return Command::SUCCESS;
    }
}
