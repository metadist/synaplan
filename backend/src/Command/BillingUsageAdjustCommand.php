<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Billing\UsageAdjustment;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Support command: moves what an account is charged in its running billing
 * month by an amount of euros.
 *
 * `app:billing:usage-adjust --user=ID --eur=X --reason=TEXT --operator=NAME`.
 * A positive X uses budget up, which is how a test walk brings an account
 * close to its limit. A negative X gives budget back as goodwill. The name
 * of the person who adjusts is required: inside a container the shell does
 * not say who is typing. The work is {@see UsageAdjustment::adjust()}; this
 * class reads and checks the options.
 */
#[AsCommand(
    name: 'app:billing:usage-adjust',
    description: 'Moves the charged usage of one account by an amount of euros, with a reason',
)]
final class BillingUsageAdjustCommand extends Command
{
    public function __construct(
        private readonly UsageAdjustment $adjustment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Id of the account (BUSER.BID)')
            ->addOption('eur', null, InputOption::VALUE_REQUIRED, 'Euros to add to the charged usage; negative gives budget back')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Why the usage is adjusted; stored with the row')
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Who adjusts: your name; stored with the row and logged')
            ->setHelp(<<<'HELP'
                Use up two euros of an account's budget:

                  <info>php %command.full_name% --user=12 --eur=2.00 --reason="test walk: bring the account near its limit" --operator=anna</info>

                Give five euros back as goodwill:

                  <info>php %command.full_name% --user=12 --eur=-5 --reason="outage on Tuesday" --operator=anna</info>

                The command writes one BUSELOG row with the action ADJUSTMENT. Its cost is
                the amount divided by the markup multiplier, so the charged usage moves by
                exactly the amount given.
                HELP);
    }

    /**
     * Checks the options, writes the adjustment, and says what was stored.
     * INVALID for options that are missing or no numbers, FAILURE when the
     * adjustment itself is refused; nothing is written in either case.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = (string) $input->getOption('user');
        $euros = (string) $input->getOption('eur');
        $reason = trim((string) $input->getOption('reason'));
        $operator = trim((string) $input->getOption('operator'));

        // Refuse before anything is written: every adjustment has an account,
        // an amount, a reason, and the name of the person who made it.
        if ('' === $reason) {
            $io->error('Give a reason with --reason. An adjustment without one is refused.');

            return Command::INVALID;
        }
        if ('' === $operator) {
            $io->error('Give your name with --operator. An adjustment that does not say who made it is refused.');

            return Command::INVALID;
        }
        if (!ctype_digit($user) || !is_numeric($euros)) {
            $io->error('Give the account id with --user and the euros with --eur, for example --user=12 --eur=2.00.');

            return Command::INVALID;
        }

        try {
            $rawCost = $this->adjustment->adjust((int) $user, (float) $euros, $reason, $operator);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('The charged usage of account %s moved by %s EUR (stored cost before the markup: %s). Operator: %s.', $user, $euros, $rawCost, $operator));

        return Command::SUCCESS;
    }
}
