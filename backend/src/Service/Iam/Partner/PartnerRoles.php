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
     * the role with this request, not with the next sync, and also when
     * the row could not be written.
     */
    public function of(User $user): PartnerRole
    {
        $userId = (int) $user->getId();
        if ($userId < 1 || !$this->iam->isPartnersEnabled()) {
            return new PartnerRole();
        }

        $this->applyEntriesNaming($user);

        $email = PartnerEnvironment::folded((string) $user->getMail());
        $link = $this->links->of($userId);
        $manages = null !== $link && PartnerCustomer::ROLE_MANAGER === $link['role'] ? $this->partners->find($link['partnerId']) : null;
        $manages = $manages instanceof Partner && !$this->isNoLongerManager($manages, $link['roleVia'] ?? null, $email) ? $manages : null;
        $distributes = [];
        $lost = null !== $link && PartnerCustomer::ROLE_MANAGER === $link['role'] && null === $manages ? [$link['partnerId']] : [];
        foreach ($this->partners->ofDistributor($userId) as $partner) {
            if ($this->isNoLongerDistributor($partner, $email)) {
                $lost[] = (int) $partner->getId();
                continue;
            }
            $distributes[] = $partner;
        }
        $this->review($user, $lost);

        // A role its source no longer gives is not answered, whether or not
        // its end could be written just now.
        return new PartnerRole($distributes, $manages);
    }

    /** The variable names the partner, and another address as its distributor. */
    private function isNoLongerDistributor(Partner $partner, string $email): bool
    {
        $entry = $this->registry->entryOf($partner);

        return null !== $entry && $entry->distributor !== $email;
    }

    /**
     * The source of the manager role no longer gives it: the variable does
     * not name the address for the partner, or the partner's sign-in names
     * no manager role. A role an administrator gave has no such source.
     */
    private function isNoLongerManager(Partner $partner, ?string $roleVia, string $email): bool
    {
        return match ($roleVia) {
            PartnerCustomer::ROLE_VIA_ENVIRONMENT => !in_array($email, $this->registry->entryOf($partner)->managers ?? [], true),
            PartnerCustomer::ROLE_VIA_CLAIM => true !== $this->registry->signInOf($partner)?->manager->isNamed(),
            default => false,
        };
    }

    /**
     * Writes the end of what the account lost into the rows, so the lists
     * of an administrator say the same as this answer.
     *
     * @param list<int> $partnerIds
     */
    private function review(User $user, array $partnerIds): void
    {
        try {
            foreach (array_unique($partnerIds) as $partnerId) {
                $partner = $this->partners->find($partnerId);
                if ($partner instanceof Partner) {
                    $this->registry->review($partner);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Partner roles of an account could not be written back from the environment', [
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);
        }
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
