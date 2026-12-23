<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\PartnerCustomerRepository;
use App\Repository\PartnerRepository;
use App\Service\Iam\Partner\PartnerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Brings the partner registry in step with the environment at once.
 *
 * It writes every partner that `PARTNERS` and `OIDC_PARTNER_ISSUERS` name,
 * and links every account a partner's sign-in made before the registry
 * existed. The install does the same by itself when a partner is needed (a
 * sign-in, the admin's list), so nobody has to run this; it is for an
 * operator who wants the numbers right now. Running it twice changes
 * nothing. The output names partners and counts, never a person.
 */
#[AsCommand(
    name: 'app:partners:sync',
    description: 'Write the partners the environment names and link the accounts of partner sign-ins.',
)]
final class PartnersSyncCommand extends Command
{
    public function __construct(
        private readonly PartnerRegistry $registry,
        private readonly PartnerRepository $partners,
        private readonly PartnerCustomerRepository $links,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->registry->sync();
        $linked = $this->registry->linkSignInAccounts();

        $rows = [];
        foreach ($this->partners->ordered() as $partner) {
            $rows[] = [
                $partner->getSlug(),
                $partner->getName(),
                $partner->getStatus(),
                $this->registry->isLocked($partner) ? 'PARTNERS' : 'stored',
                null === $this->registry->signInOf($partner) ? 'no' : 'yes',
                $this->links->countOf((int) $partner->getId()),
                $linked[$partner->getSlug()] ?? 0,
            ];
        }

        if ([] === $rows) {
            $io->writeln('No partner. Set PARTNERS or OIDC_PARTNER_ISSUERS, or add one in the admin.');

            return Command::SUCCESS;
        }
        $io->table(['Slug', 'Name', 'Status', 'From', 'Sign-in', 'Customers', 'Linked now'], $rows);

        return Command::SUCCESS;
    }
}
