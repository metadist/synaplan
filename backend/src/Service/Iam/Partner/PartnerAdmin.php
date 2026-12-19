<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Entity\User;
use App\Repository\PartnerRepository;
use App\Repository\UserRepository;
use App\Service\Auth\Provider\OidcPartnerEnvironment;
use App\Service\Iam\AuditLogWriter;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * What an administrator changes in the partner registry: partners, their
 * distributor, and which accounts are a partner's customers or managers.
 *
 * A partner the `PARTNERS` variable names is changed there, not here. An
 * account that signs in through a partner stays that partner's customer;
 * {@see PartnerCustomers} holds that rule.
 */
final readonly class PartnerAdmin
{
    public function __construct(
        private PartnerRepository $partners,
        private PartnerRegistry $registry,
        private PartnerCustomers $customers,
        private UserRepository $users,
        private AuditLogWriter $audit,
    ) {
    }

    /**
     * @param array<string, mixed> $data slug, name, and optionally status, affiliateRef, distributorEmail
     *
     * @throws PartnerRefusedException
     */
    public function create(array $data, int $actorId, string $ip = ''): Partner
    {
        $slug = $data['slug'] ?? null;
        if (!is_string($slug) || 1 !== preg_match('/^'.OidcPartnerEnvironment::SLUG_PATTERN.'$/', $slug)) {
            throw new PartnerRefusedException(PartnerRefusal::Invalid, 'The slug takes 1 to 32 lower-case letters, digits and hyphens, and starts and ends with a letter or a digit.');
        }
        if ($this->registry->namesSlug($slug)) {
            // Also before its row exists: the variable's partner is never
            // made from a request's fields.
            throw new PartnerRefusedException(PartnerRefusal::FromEnvironment, 'The PARTNERS variable names this partner. Change it there.');
        }
        if (null !== $this->registry->bySlug($slug)) {
            throw new PartnerRefusedException(PartnerRefusal::Taken, 'A partner with this slug exists.');
        }
        $name = self::name($data['name'] ?? null);
        $status = self::status($data['status'] ?? Partner::STATUS_ACTIVE);
        $affiliateRef = $this->affiliateRef($data['affiliateRef'] ?? null, null);
        $distributor = $this->distributor($data['distributorEmail'] ?? null);

        $distributorId = null === $distributor ? null : (int) $distributor->getId();
        // The row and its audit row are written together, or neither is.
        $partner = $this->partners->atomically(function () use ($slug, $name, $status, $affiliateRef, $distributorId, $actorId, $ip): ?Partner {
            $partner = $this->partners->insert($slug, $name, $status, $affiliateRef, $distributorId);
            if ($partner instanceof Partner) {
                $this->audit->append($actorId, 'partner.create', PartnerCustomers::AUDIT_RESOURCE, (string) $partner->getId(), [
                    'partner' => $slug,
                    'distributor_id' => $distributorId,
                ], $ip);
            }

            return $partner;
        });
        if (!$partner instanceof Partner) {
            throw new PartnerRefusedException(PartnerRefusal::Taken, 'A partner with this slug or this affiliate reference was added at the same moment.');
        }

        return $partner;
    }

    /**
     * Changes the fields the request names and leaves the others.
     *
     * @param array<string, mixed> $data any of name, status, affiliateRef, distributorEmail
     *
     * @throws PartnerRefusedException
     */
    public function update(Partner $partner, array $data, int $actorId, string $ip = ''): Partner
    {
        if ($this->registry->isLocked($partner)) {
            throw new PartnerRefusedException(PartnerRefusal::FromEnvironment, 'The PARTNERS variable names this partner. Change it there.');
        }

        // Every field is checked before the partner is touched: a request
        // that is refused for one field changes none.
        $set = [];
        if (array_key_exists('name', $data)) {
            $set['name'] = self::name($data['name']);
        }
        if (array_key_exists('status', $data)) {
            $set['status'] = self::status($data['status']);
        }
        if (array_key_exists('affiliateRef', $data)) {
            $set['affiliateRef'] = $this->affiliateRef($data['affiliateRef'], $partner);
        }
        if (array_key_exists('distributorEmail', $data)) {
            $set['distributor'] = $this->distributor($data['distributorEmail'])?->getId();
        }
        if ([] === $set) {
            return $partner;
        }

        try {
            // The row is held and read again before the fields are set: a
            // field this request does not name keeps what another request
            // wrote since the partner was loaded. The row and its audit row
            // are written together, or neither is.
            $this->customers->holding($partner, function () use ($partner, $set, $actorId, $ip): void {
                $this->partners->reload($partner);
                $this->write($partner, $set);
                $this->audit->append($actorId, 'partner.update', PartnerCustomers::AUDIT_RESOURCE, (string) $partner->getId(), [
                    'partner' => $partner->getSlug(),
                    'changed' => array_keys($set),
                    'status' => $partner->getStatus(),
                    'distributor_id' => $partner->getDistributorId(),
                ], $ip);
            });
        } catch (UniqueConstraintViolationException) {
            // Another request took the reference after this one looked.
            throw new PartnerRefusedException(PartnerRefusal::Taken, 'Another partner has this affiliate reference.');
        } finally {
            $this->partners->reload($partner);
        }

        return $partner;
    }

    /**
     * Removes a partner that has no customer and that the environment does
     * not name. Pausing is the way to stop a partner that has customers.
     *
     * @throws PartnerRefusedException
     */
    public function remove(Partner $partner, int $actorId, string $ip = ''): void
    {
        if ($this->registry->isLocked($partner) || null !== $this->registry->signInOf($partner)) {
            throw new PartnerRefusedException(PartnerRefusal::FromEnvironment, 'The environment names this partner or its sign-in. Remove it there first.');
        }
        // The partner's row is held from the count to the removal, so a
        // customer linked at the same moment is either counted or refused.
        $this->customers->holding($partner, function () use ($partner, $actorId, $ip): void {
            if ($this->customers->countOf($partner) > 0) {
                throw new PartnerRefusedException(PartnerRefusal::InUse, 'The partner has customers. Pause it, or move its customers first.');
            }

            $id = (string) $partner->getId();
            $slug = $partner->getSlug();
            $this->customers->dropLeftovers($partner);
            $this->partners->delete($partner);
            $this->audit->append($actorId, 'partner.delete', PartnerCustomers::AUDIT_RESOURCE, $id, ['partner' => $slug], $ip);
        });
    }

    /**
     * Makes the account with this address a customer of the partner, or
     * moves it there, and sets its role.
     *
     * @return array{id: int, email: string, via: string, role: string, roleVia: string|null}
     *
     * @throws PartnerRefusedException
     */
    public function assign(Partner $partner, mixed $email, mixed $role, int $actorId, string $ip = ''): array
    {
        if (!is_string($role) || !in_array($role, PartnerCustomer::ROLES, true)) {
            throw new PartnerRefusedException(PartnerRefusal::Invalid, 'The role is customer or manager.');
        }
        $user = $this->account($email);
        if (!$user instanceof User) {
            throw new PartnerRefusedException(PartnerRefusal::AccountNotFound, 'No account has this address.');
        }
        $userId = (int) $user->getId();

        // A link or a move and its role are one transaction: a request that
        // fails leaves the account where it was.
        $this->customers->assign($user, $partner, $actorId, $ip, PartnerCustomer::ROLE_MANAGER === $role);

        $link = $this->customers->of($userId);
        if (null === $link || $link['partnerId'] !== (int) $partner->getId()) {
            throw new PartnerRefusedException(PartnerRefusal::OtherPartner, 'The account is the customer of another partner.');
        }

        return ['id' => $userId, 'email' => (string) $user->getMail(), 'via' => $link['via'], 'role' => $link['role'], 'roleVia' => $link['roleVia']];
    }

    /**
     * Takes an account out of the partner, and out of no other: an account
     * that was moved in the same moment keeps its new partner.
     *
     * @throws PartnerRefusedException
     */
    public function unlink(Partner $partner, int $userId, int $actorId, string $ip = ''): void
    {
        $user = $this->users->find($userId);
        if (!$user instanceof User || !$this->customers->unlink($user, $actorId, $ip, $partner)) {
            throw new PartnerRefusedException(PartnerRefusal::AccountNotFound, 'The account is not a customer of this partner.');
        }
    }

    /**
     * @param array<string, mixed> $set the checked values, by field
     */
    private function write(Partner $partner, array $set): void
    {
        if (array_key_exists('name', $set)) {
            $partner->setName((string) $set['name']);
        }
        if (array_key_exists('status', $set)) {
            $partner->setStatus((string) $set['status']);
        }
        if (array_key_exists('affiliateRef', $set)) {
            $partner->setAffiliateRef(null === $set['affiliateRef'] ? null : (string) $set['affiliateRef']);
        }
        if (array_key_exists('distributor', $set)) {
            $partner->setDistributorId(null === $set['distributor'] ? null : (int) $set['distributor']);
        }
        $this->partners->write($partner);
    }

    private static function name(mixed $name): string
    {
        $name = is_string($name) ? trim($name) : '';
        if ('' === $name || mb_strlen($name) > Partner::NAME_MAX_LENGTH) {
            throw new PartnerRefusedException(PartnerRefusal::Invalid, 'The name takes 1 to '.Partner::NAME_MAX_LENGTH.' characters.');
        }

        return $name;
    }

    private static function status(mixed $status): string
    {
        if (!is_string($status) || !in_array($status, Partner::STATUSES, true)) {
            throw new PartnerRefusedException(PartnerRefusal::Invalid, 'The status is active or paused.');
        }

        return $status;
    }

    /**
     * @param Partner|null $own the partner that may already hold the reference
     */
    private function affiliateRef(mixed $affiliateRef, ?Partner $own): ?string
    {
        if (null === $affiliateRef || '' === $affiliateRef) {
            return null;
        }
        if (!is_string($affiliateRef) || 1 !== preg_match(PartnerEnvironment::AFFILIATE_REF_PATTERN, $affiliateRef)) {
            throw new PartnerRefusedException(PartnerRefusal::Invalid, 'The affiliate reference takes 1 to 64 letters, digits and . _ : -');
        }
        $holder = $this->registry->byAffiliateRef($affiliateRef);
        if (null !== $holder && $holder->getId() !== $own?->getId()) {
            throw new PartnerRefusedException(PartnerRefusal::Taken, 'Another partner has this affiliate reference.');
        }

        return $affiliateRef;
    }

    /**
     * The account an administrator names as distributor. Any account may
     * be one; the list shows through which partner it signs in.
     */
    private function distributor(mixed $email): ?User
    {
        if (null === $email || '' === $email) {
            return null;
        }
        $user = $this->account($email);
        if (!$user instanceof User) {
            throw new PartnerRefusedException(PartnerRefusal::AccountNotFound, 'No account has this address.');
        }

        return $user;
    }

    /** The account whose address is exactly this one; the column ignores case and accents. */
    private function account(mixed $email): ?User
    {
        if (!is_string($email) || '' === trim($email)) {
            return null;
        }
        $folded = PartnerEnvironment::folded($email);
        $user = $this->users->findByEmail($folded);

        return $user instanceof User && PartnerEnvironment::folded((string) $user->getMail()) === $folded ? $user : null;
    }
}
