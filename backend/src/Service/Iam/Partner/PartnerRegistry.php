<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Entity\User;
use App\Repository\PartnerCustomerRepository;
use App\Repository\PartnerRepository;
use App\Repository\UserRepository;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use Psr\Log\LoggerInterface;

/**
 * The partners of this install: the rows of `BPARTNERS`, kept in step with
 * the environment.
 *
 * - A partner the `PARTNERS` variable names is the variable's: its name,
 *   distributor, status, affiliate reference and managers are written from
 *   it on every sync, and the admin shows it locked.
 * - Every sign-in partner (`OIDC_PARTNER_ISSUERS`) is a partner too. When
 *   `PARTNERS` does not name it, it gets a row with the sign-in's name, and
 *   an administrator edits the rest.
 * - A slug the environment no longer names keeps its row, its customers and
 *   its distributor, and an administrator edits it from then on. The
 *   managers the variable named lose the role: nobody names them any more.
 *
 * Rows are written when they are needed: a sign-in through the partner, the
 * admin's list, an account the variable names, `app:partners:sync`. A sync
 * writes only what differs, so running it again changes nothing.
 *
 * From the environment an email names an account only when the two are the
 * same address, the account's address is verified, and the account was not
 * made by another partner's sign-in: that partner's provider chose the
 * address, so it proves nothing here.
 */
final readonly class PartnerRegistry
{
    public function __construct(
        private PartnerEnvironment $environment,
        private OidcProviders $signIns,
        private PartnerRepository $partners,
        private PartnerCustomerRepository $links,
        private PartnerCustomers $customers,
        private UserRepository $users,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Writes every partner the environment names, and takes back the
     * manager roles whose source names nobody any more: a claim no sign-in
     * reads, an entry that left `PARTNERS`.
     */
    public function sync(): void
    {
        foreach ($this->environment->entries() as $entry) {
            $this->apply($entry);
        }
        foreach ($this->signIns->partners() as $signIn) {
            if (null !== $signIn->slug && null === $this->environment->entry($signIn->slug)) {
                $this->partners->findOrCreate($signIn->slug, $signIn->name);
            }
        }
        $partnerIds = array_keys($this->links->managersBySource(PartnerCustomer::ROLE_VIA_CLAIM) + $this->links->managersBySource(PartnerCustomer::ROLE_VIA_ENVIRONMENT));
        foreach ($partnerIds as $partnerId) {
            $partner = $this->partners->find($partnerId);
            if ($partner instanceof Partner) {
                $this->releaseUnnamedRoles($partner, $this->signInOf($partner));
            }
        }
    }

    /**
     * The partner of a sign-in, made when it has no row yet.
     */
    public function forSignIn(OidcProvider $signIn): Partner
    {
        $slug = (string) $signIn->slug;
        $entry = $this->environment->entry($slug);
        $partner = null === $entry ? $this->partners->findOrCreate($slug, $signIn->name) : $this->apply($entry);
        $this->releaseUnnamedRoles($partner, $signIn);

        return $partner;
    }

    /**
     * Brings one partner in step with the environment as it is now: its
     * entry is written again, or, when `PARTNERS` no longer names it, the
     * roles the variable gave are taken back.
     */
    public function review(Partner $partner): void
    {
        $entry = $this->environment->entry($partner->getSlug());
        if (null !== $entry) {
            $this->apply($entry);

            return;
        }
        $this->releaseUnnamedRoles($partner, $this->signInOf($partner));
    }

    /** The `PARTNERS` variable names the slug, with or without a row yet. */
    public function namesSlug(string $slug): bool
    {
        return null !== $this->environment->entry($slug);
    }

    /**
     * Takes back the manager roles of a source that names nobody any more.
     * A partner whose sign-in names no manager role, or that has no sign-in,
     * has no manager by a claim. A partner that `PARTNERS` does not name
     * has no manager from the environment. Its customers stay, and so do
     * the managers an administrator named.
     */
    private function releaseUnnamedRoles(Partner $partner, ?OidcProvider $signIn): void
    {
        $unnamed = [];
        if (null === $signIn || !$signIn->manager->isNamed()) {
            $unnamed[] = PartnerCustomer::ROLE_VIA_CLAIM;
        }
        if (null === $this->environment->entry($partner->getSlug())) {
            $unnamed[] = PartnerCustomer::ROLE_VIA_ENVIRONMENT;
        }
        foreach ($unnamed as $source) {
            foreach ($this->links->managerIds((int) $partner->getId(), $source) as $userId) {
                $this->customers->setManager($userId, $partner, false, $source);
            }
        }
    }

    /**
     * Writes one entry of `PARTNERS` into its row: the variable wins over
     * what is stored.
     */
    public function apply(PartnerEntry $entry): Partner
    {
        $partner = $this->partners->findOrCreate($entry->slug, $entry->name);

        $distributorId = null === $entry->distributor ? null : $this->account($entry->distributor, $entry, 'distributor')?->getId();
        $affiliateRef = $this->freeAffiliateRef($entry, $partner);
        if ($partner->getName() !== $entry->name
            || $partner->getStatus() !== $entry->status
            || $partner->getDistributorId() !== $distributorId
            || $partner->getAffiliateRef() !== $affiliateRef
        ) {
            $partner->setName($entry->name);
            $partner->setStatus($entry->status);
            $partner->setDistributorId($distributorId);
            $partner->setAffiliateRef($affiliateRef);
            $this->partners->write($partner);
        }

        $this->applyManagers($entry, $partner);

        return $partner;
    }

    /**
     * Links every account a partner's sign-in made that has no link yet:
     * the accounts from before the registry existed. An account is linked
     * at its next sign-in anyway; this does all of them at once.
     *
     * @return array<string, int> how many accounts were linked, by slug
     */
    public function linkSignInAccounts(): array
    {
        $linked = [];
        foreach ($this->partners->ordered() as $partner) {
            $count = 0;
            foreach ($this->links->unlinkedSignInAccounts($partner->getSlug()) as $userId) {
                $user = $this->users->find($userId);
                if ($user instanceof User
                    && $partner->getSlug() === $user->getOidcPartner()
                    && $this->customers->link($user, $partner, PartnerCustomer::VIA_OIDC)
                ) {
                    ++$count;
                }
            }
            if ($count > 0) {
                $linked[$partner->getSlug()] = $count;
            }
        }

        return $linked;
    }

    public function bySlug(string $slug): ?Partner
    {
        return $this->partners->findBySlug($slug);
    }

    public function byAffiliateRef(string $affiliateRef): ?Partner
    {
        return '' === $affiliateRef ? null : $this->partners->findOneBy(['affiliateRef' => $affiliateRef]);
    }

    /** The `PARTNERS` variable names the partner: it is changed there. */
    public function isLocked(Partner $partner): bool
    {
        return null !== $this->environment->entry($partner->getSlug());
    }

    /** The partner's own sign-in, turned on or off, when it has one. */
    public function signInOf(Partner $partner): ?OidcProvider
    {
        foreach ($this->signIns->partners() as $signIn) {
            if ($signIn->slug === $partner->getSlug()) {
                return $signIn;
            }
        }

        return null;
    }

    /**
     * The entries that name the address, as distributor or as manager.
     *
     * @return list<PartnerEntry>
     */
    public function entriesNaming(string $email): array
    {
        $email = PartnerEnvironment::folded($email);

        return array_values(array_filter(
            $this->environment->entries(),
            static fn (PartnerEntry $entry): bool => $entry->distributor === $email || in_array($email, $entry->managers, true),
        ));
    }

    public function entryOf(Partner $partner): ?PartnerEntry
    {
        return $this->environment->entry($partner->getSlug());
    }

    /**
     * The account an address of the environment names, or null with a log
     * line that says why not. The line names the partner and the field,
     * never the address.
     */
    private function account(string $email, PartnerEntry $entry, string $field): ?User
    {
        $user = $this->users->findByEmail($email);
        $reason = match (true) {
            // The column compares without case and accents; the address has to be the same one.
            !$user instanceof User, PartnerEnvironment::folded((string) $user->getMail()) !== $email => 'no account has the address',
            !$user->isEmailVerified() => 'the address of the account is not verified',
            null !== $user->getOidcPartner() && $user->getOidcPartner() !== $entry->slug => 'the account was made by the sign-in of another partner',
            default => null,
        };
        if (null !== $reason) {
            $this->logger->warning('Partner entry: an address names no usable account', [
                'slug' => $entry->slug,
                'field' => $field,
                'reason' => $reason,
            ]);

            return null;
        }

        return $user;
    }

    /**
     * The entry's affiliate reference, or the stored one when another
     * partner's row already holds the entry's.
     */
    private function freeAffiliateRef(PartnerEntry $entry, Partner $partner): ?string
    {
        if (null === $entry->affiliateRef || $entry->affiliateRef === $partner->getAffiliateRef()) {
            return $entry->affiliateRef;
        }
        $holder = $this->byAffiliateRef($entry->affiliateRef);
        if ($holder instanceof Partner && $holder->getId() !== $partner->getId()) {
            $this->logger->error('Partner entry: the affiliate reference belongs to another partner', [
                'slug' => $entry->slug,
                'holder' => $holder->getSlug(),
            ]);

            return $partner->getAffiliateRef();
        }

        return $entry->affiliateRef;
    }

    /**
     * The entry's managers and nobody else hold the role from the
     * environment. A manager is a customer of the partner: an account
     * without a partner becomes one, an account of another partner is left
     * alone.
     */
    private function applyManagers(PartnerEntry $entry, Partner $partner): void
    {
        $partnerId = (int) $partner->getId();
        $named = [];
        foreach ($entry->managers as $email) {
            $user = $this->account($email, $entry, 'managers');
            if (!$user instanceof User) {
                continue;
            }
            $userId = (int) $user->getId();
            try {
                $this->customers->link($user, $partner, PartnerCustomer::VIA_ADMIN);
            } catch (PartnerRefusedException $e) {
                $this->logger->warning('Partner entry: a manager cannot become a customer of the partner', [
                    'slug' => $entry->slug,
                    'reason' => $e->reason->value,
                ]);
                continue;
            }
            if (($this->links->of($userId)['partnerId'] ?? null) !== $partnerId) {
                $this->logger->warning('Partner entry: a manager is a customer of another partner', ['slug' => $entry->slug]);
                continue;
            }
            $this->customers->setManager($userId, $partner, true, PartnerCustomer::ROLE_VIA_ENVIRONMENT);
            $named[] = $userId;
        }

        foreach ($this->links->managerIds($partnerId, PartnerCustomer::ROLE_VIA_ENVIRONMENT) as $userId) {
            if (!in_array($userId, $named, true)) {
                $this->customers->setManager($userId, $partner, false, PartnerCustomer::ROLE_VIA_ENVIRONMENT);
            }
        }
    }
}
