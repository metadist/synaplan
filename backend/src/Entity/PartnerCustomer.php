<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PartnerCustomerRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * The one partner of an account, the door it came through and its role at
 * the partner. The account is the key, so an account never has two.
 *
 * A manager is one of the partner's accounts that may see the partner's
 * other accounts. It is no administrator of the install.
 */
#[ORM\Entity(repositoryClass: PartnerCustomerRepository::class)]
#[ORM\Table(name: 'BPARTNERCUSTOMERS')]
#[ORM\Index(columns: ['BPARTNERID'], name: 'idx_partnercustomer_partner')]
class PartnerCustomer
{
    /** The first sign-in through the partner's own sign-in. */
    public const VIA_OIDC = 'oidc';
    public const VIA_AFFILIATE = 'affiliate';
    public const VIA_IMPORT = 'import';
    /** An administrator linked the account by hand, or the environment named it. */
    public const VIA_ADMIN = 'admin';
    public const VIA_MAIN_GROUP = 'main_group';

    public const ROLE_CUSTOMER = 'customer';
    public const ROLE_MANAGER = 'manager';
    public const ROLES = [self::ROLE_CUSTOMER, self::ROLE_MANAGER];

    /** Who made the account a manager. */
    public const ROLE_VIA_ADMIN = 'admin';
    public const ROLE_VIA_ENVIRONMENT = 'environment';
    /** The role in the token of the partner's sign-in. */
    public const ROLE_VIA_CLAIM = 'claim';

    #[ORM\Id]
    #[ORM\Column(name: 'BUSERID', type: 'bigint')]
    private int $userId;

    #[ORM\Column(name: 'BPARTNERID', type: 'bigint')]
    private int $partnerId;

    #[ORM\Column(name: 'BVIA', length: 16)]
    private string $via;

    #[ORM\Column(name: 'BROLE', length: 16, options: ['default' => self::ROLE_CUSTOMER])]
    private string $role = self::ROLE_CUSTOMER;

    #[ORM\Column(name: 'BROLEVIA', length: 16, nullable: true)]
    private ?string $roleVia = null;

    #[ORM\Column(name: 'BCREATED', type: 'bigint')]
    private int $created;

    public function __construct(int $userId, int $partnerId, string $via)
    {
        $this->userId = $userId;
        $this->partnerId = $partnerId;
        $this->via = $via;
        $this->created = time();
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function getPartnerId(): int
    {
        return $this->partnerId;
    }

    public function getVia(): string
    {
        return $this->via;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function getRoleVia(): ?string
    {
        return $this->roleVia;
    }

    public function isManager(): bool
    {
        return self::ROLE_MANAGER === $this->role;
    }

    /** The account signs in through the partner: the link is the sign-in's. */
    public function isSetBySignIn(): bool
    {
        return self::VIA_OIDC === $this->via;
    }

    public function getCreated(): int
    {
        return $this->created;
    }
}
