<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Entity\User;
use App\Repository\PartnerCustomerRepository;
use App\Repository\PartnerRepository;
use App\Service\Iam\IamConfig;
use Psr\Log\LoggerInterface;

/**
 * Answers what an account is in the partner hierarchy. Every page and
 * route of a distributor or a partner's manager asks here, so the switch
 * and the rules sit in one place.
 */
final readonly class PartnerRoles
{
    public function __construct(
        private IamConfig $iam,
        private PartnerRegistry $registry,
        private PartnerRepository $partners,
        private PartnerCustomerRepository $links,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The account's role, read from the rows. While the switch is off
     * nobody has one.
     *
     * The entries of `PARTNERS` that name the account's address are written
     * first, so a distributor or a manager the environment names needs no
     * command and no restart after its account exists.
     */
    public function of(User $user): PartnerRole
    {
        $userId = (int) $user->getId();
        if ($userId < 1 || !$this->iam->isPartnersEnabled()) {
            return new PartnerRole();
        }

        $this->applyEntriesNaming($user);

        $link = $this->links->of($userId);
        $manages = null !== $link && PartnerCustomer::ROLE_MANAGER === $link['role']
            ? $this->partners->find($link['partnerId'])
            : null;

        return new PartnerRole($this->partners->ofDistributor($userId), $manages instanceof Partner ? $manages : null);
    }

    private function applyEntriesNaming(User $user): void
    {
        try {
            foreach ($this->registry->entriesNaming((string) $user->getMail()) as $entry) {
                $this->registry->apply($entry);
            }
        } catch (\Throwable $e) {
            // The rows answer as they are: a role is never guessed.
            $this->logger->error('Partner entries could not be applied for an account', [
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);
        }
    }
}
