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
     * command and no restart after its account exists. What the account
     * holds from the variable is then checked against the variable as it
     * is now, so a distributor or a manager taken out of `PARTNERS` loses
     * the role with this request, not with the next sync.
     */
    public function of(User $user): PartnerRole
    {
        $userId = (int) $user->getId();
        if ($userId < 1 || !$this->iam->isPartnersEnabled()) {
            return new PartnerRole();
        }

        $this->applyEntriesNaming($user);

        $link = $this->links->of($userId);
        $distributes = $this->partners->ofDistributor($userId);
        if ($this->tookBack($user, $link, $distributes)) {
            $link = $this->links->of($userId);
            $distributes = $this->partners->ofDistributor($userId);
        }
        $manages = null !== $link && PartnerCustomer::ROLE_MANAGER === $link['role']
            ? $this->partners->find($link['partnerId'])
            : null;

        return new PartnerRole($distributes, $manages instanceof Partner ? $manages : null);
    }

    /**
     * Reviews the partners where the account holds something the variable
     * no longer gives it: a distributor another address replaced, a
     * manager whose address left the entry or whose entry left the
     * variable. A partner without an entry keeps the distributor an
     * administrator set.
     *
     * @param array{partnerId: int, role: string, roleVia: string|null}|null $link
     * @param list<Partner>                                                  $distributes
     *
     * @return bool true when a partner was reviewed and the rows are to be read again
     */
    private function tookBack(User $user, ?array $link, array $distributes): bool
    {
        $email = PartnerEnvironment::folded((string) $user->getMail());
        $stale = array_values(array_filter($distributes, function (Partner $partner) use ($email): bool {
            $entry = $this->registry->entryOf($partner);

            return null !== $entry && $entry->distributor !== $email;
        }));
        if (null !== $link && PartnerCustomer::ROLE_VIA_ENVIRONMENT === $link['roleVia']) {
            $partner = $this->partners->find($link['partnerId']);
            if ($partner instanceof Partner && !in_array($email, $this->registry->entryOf($partner)->managers ?? [], true)) {
                $stale[] = $partner;
            }
        }

        try {
            foreach ($stale as $partner) {
                $this->registry->review($partner);
            }
        } catch (\Throwable $e) {
            // The rows answer as they are: a role is never guessed.
            $this->logger->error('Partner roles of an account could not be checked against the environment', [
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);
        }

        return [] !== $stale;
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
