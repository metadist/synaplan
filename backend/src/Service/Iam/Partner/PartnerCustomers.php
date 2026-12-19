<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Entity\User;
use App\Repository\PartnerCustomerRepository;
use App\Service\Iam\AuditLogWriter;

/**
 * Which partner an account belongs to. Every write of a link goes through
 * here, and each writes an audit row in the same transaction: a link never
 * changes without its row, and a row never tells of a change that was not
 * written.
 *
 * - An account has at most one partner. The first door that links it wins:
 *   a later door changes nothing.
 * - An account a partner's sign-in made is that partner's customer for as
 *   long as it exists. No door links it to another partner, and nobody
 *   moves or unlinks it.
 * - A paused partner takes no new customer. Its customers keep everything.
 * - Only an administrator moves or unlinks a customer.
 */
final readonly class PartnerCustomers
{
    public const AUDIT_RESOURCE = 'partner';

    /** Who gave a manager role, from the weakest to the strongest. */
    private const array GRANT_RANK = [
        PartnerCustomer::ROLE_VIA_CLAIM => 1,
        PartnerCustomer::ROLE_VIA_ENVIRONMENT => 2,
        PartnerCustomer::ROLE_VIA_ADMIN => 3,
    ];

    public function __construct(
        private PartnerCustomerRepository $links,
        private AuditLogWriter $audit,
    ) {
    }

    /**
     * @return array{partnerId: int, via: string, role: string, roleVia: string|null, created: int}|null
     */
    public function of(int $userId): ?array
    {
        return $this->links->of($userId);
    }

    /** How many accounts are the partner's customers, closed ones included. */
    public function countOf(Partner $partner): int
    {
        return $this->links->countOf((int) $partner->getId());
    }

    /**
     * Runs a change of the partner's links, or of the partner itself, in
     * one transaction that holds the partner's row. A link and the removal
     * of its partner never pass each other: the second waits, and then
     * finds the partner gone or the customer there.
     *
     * @template T
     *
     * @param \Closure(): T $change
     *
     * @return T
     *
     * @throws PartnerRefusedException when the partner is gone
     */
    public function holding(Partner $partner, \Closure $change): mixed
    {
        return $this->links->atomically(function () use ($partner, $change): mixed {
            if (!$this->links->holdPartner((int) $partner->getId())) {
                throw new PartnerRefusedException(PartnerRefusal::NotFound, 'The partner was removed.');
            }

            return $change();
        });
    }

    /**
     * Links the account through a door when it has no partner yet.
     *
     * @param int $actorId the account that decided it; 0 for the environment
     *
     * @return bool true when this call wrote the link
     *
     * @throws PartnerRefusedException when the account's sign-in belongs to another partner, the partner is paused and the account has no partner yet, or the partner is gone
     */
    public function link(User $user, Partner $partner, string $via, int $actorId = 0, string $ip = ''): bool
    {
        $userId = (int) $user->getId();
        $signInSlug = $user->getOidcPartner();
        if (null !== $signInSlug && $signInSlug !== $partner->getSlug()) {
            throw new PartnerRefusedException(PartnerRefusal::SetBySignIn);
        }
        if (null !== $signInSlug) {
            // The partner's own sign-in made the account: whichever door
            // comes first, the link is the sign-in's.
            $via = PartnerCustomer::VIA_OIDC;
        } elseif (PartnerCustomer::VIA_OIDC === $via) {
            throw new \LogicException('Only an account of a partner sign-in is linked through it.');
        }
        if (null !== $this->links->of($userId)) {
            // The first door won. Nothing is held and nothing is written,
            // which is every sign-in after the first.
            return false;
        }
        if (null === $signInSlug && $partner->isPaused()) {
            // A paused partner takes no new customer and keeps its own.
            throw new PartnerRefusedException(PartnerRefusal::Paused);
        }

        return $this->holding($partner, function () use ($userId, $partner, $via, $actorId, $ip): bool {
            if (!$this->links->insertIfAbsent($userId, (int) $partner->getId(), $via)) {
                return false;
            }
            $this->audit->append($actorId, 'partner.link', self::AUDIT_RESOURCE, (string) $partner->getId(), [
                'user_id' => $userId,
                'partner' => $partner->getSlug(),
                'via' => $via,
            ], $ip);

            return true;
        });
    }

    /**
     * An administrator gives the account a partner: a link when it has
     * none, a move when it has another.
     *
     * @throws PartnerRefusedException
     */
    public function assign(User $user, Partner $partner, int $actorId, string $ip = ''): void
    {
        $userId = (int) $user->getId();
        $link = $this->links->of($userId);
        if (null === $link) {
            if (!$this->link($user, $partner, PartnerCustomer::VIA_ADMIN, $actorId, $ip)) {
                // Another door linked it in between: decide again on what is there.
                $this->assign($user, $partner, $actorId, $ip);
            }

            return;
        }
        if ($link['partnerId'] === (int) $partner->getId()) {
            return;
        }
        if (null !== $user->getOidcPartner() || PartnerCustomer::VIA_OIDC === $link['via']) {
            throw new PartnerRefusedException(PartnerRefusal::SetBySignIn);
        }
        if ($partner->isPaused()) {
            throw new PartnerRefusedException(PartnerRefusal::Paused);
        }

        $moved = $this->holding($partner, function () use ($userId, $partner, $link, $actorId, $ip): bool {
            if (!$this->links->move($userId, $link, (int) $partner->getId())) {
                return false;
            }
            $this->audit->append($actorId, 'partner.move', self::AUDIT_RESOURCE, (string) $partner->getId(), [
                'user_id' => $userId,
                'partner' => $partner->getSlug(),
                'from_partner_id' => $link['partnerId'],
            ], $ip);

            return true;
        });
        if (!$moved) {
            // Another request moved or removed the link since it was read:
            // decide again on what is there.
            $this->assign($user, $partner, $actorId, $ip);
        }
    }

    /**
     * An administrator takes the account out of its partner. Only the link
     * that was read is removed: an account another request moved in between
     * keeps its new partner.
     *
     * @param Partner|null $of the partner the account is taken out of; null for whichever it has
     *
     * @return bool true when this call removed the link
     *
     * @throws PartnerRefusedException when the account signs in through its partner
     */
    public function unlink(User $user, int $actorId, string $ip = '', ?Partner $of = null): bool
    {
        $userId = (int) $user->getId();
        $link = $this->links->of($userId);
        if (null === $link || (null !== $of && $link['partnerId'] !== (int) $of->getId())) {
            return false;
        }
        if (null !== $user->getOidcPartner() || PartnerCustomer::VIA_OIDC === $link['via']) {
            throw new PartnerRefusedException(PartnerRefusal::SetBySignIn);
        }

        return $this->links->atomically(function () use ($userId, $link, $actorId, $ip): bool {
            if (!$this->links->deleteOf($userId, $link)) {
                return false;
            }
            $this->audit->append($actorId, 'partner.unlink', self::AUDIT_RESOURCE, (string) $link['partnerId'], [
                'user_id' => $userId,
            ], $ip);

            return true;
        });
    }

    /**
     * Makes a customer of the partner one of its managers, or takes the
     * role back. A manager sees the partner's customers and nothing else:
     * the role is never an administrator's.
     *
     * @param string $source who decides: an administrator, the environment or the sign-in's claim
     *
     * @return bool true when the role changed
     */
    public function setManager(int $userId, Partner $partner, bool $manager, string $source, int $actorId = 0, string $ip = ''): bool
    {
        $link = $this->links->of($userId);
        if (null === $link || $link['partnerId'] !== (int) $partner->getId()) {
            return false;
        }
        $isManager = PartnerCustomer::ROLE_MANAGER === $link['role'];
        if ($manager && $isManager && (self::GRANT_RANK[$source] ?? 0) <= (self::GRANT_RANK[$link['roleVia']] ?? 0)) {
            // A grant stays with the strongest source that gave it: a claim
            // never takes over a role of the environment or an
            // administrator, and the environment never one of an
            // administrator. Each takes back only what is its own, so the
            // administrator's manager stays when the variable drops the name.
            return false;
        }
        if (!$manager && (!$isManager || (PartnerCustomer::ROLE_VIA_ADMIN !== $source && $link['roleVia'] !== $source))) {
            // The environment and a claim take back only what they gave.
            return false;
        }

        $role = $manager ? PartnerCustomer::ROLE_MANAGER : PartnerCustomer::ROLE_CUSTOMER;

        return $this->links->atomically(function () use ($userId, $partner, $link, $role, $manager, $source, $actorId, $ip): bool {
            if (!$this->links->setRole($userId, $link, $role, $manager ? $source : null)) {
                // Another request changed the link since it was read. What it
                // wrote stands; this source decides again at its next turn.
                return false;
            }
            $this->audit->append($actorId, 'partner.update', self::AUDIT_RESOURCE, (string) $partner->getId(), [
                'user_id' => $userId,
                'partner' => $partner->getSlug(),
                'role' => $role,
                'via' => $source,
            ], $ip);

            return true;
        });
    }

    /**
     * Ends a manager role that a sign-in's claim gave, without an audit
     * row. Only for the moment the audited change failed: a role the
     * partner took away does not stay because the audit log is away. The
     * caller logs it.
     *
     * @return bool true when this call ended the role
     */
    public function endClaimRole(int $userId, Partner $partner): bool
    {
        $link = $this->links->of($userId);
        if (null === $link
            || $link['partnerId'] !== (int) $partner->getId()
            || PartnerCustomer::ROLE_MANAGER !== $link['role']
            || PartnerCustomer::ROLE_VIA_CLAIM !== $link['roleVia']
        ) {
            return false;
        }

        return $this->links->setRole($userId, $link, PartnerCustomer::ROLE_CUSTOMER, null);
    }

    /** Erasing an account removes its link; nothing else of it is kept. */
    public function forget(int $userId): int
    {
        return $this->links->delete($userId);
    }
}
