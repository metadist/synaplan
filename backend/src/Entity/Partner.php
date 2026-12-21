<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PartnerRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A partner: a company that brings customers to this install, through a
 * sign-in of its own, an affiliate link, a list or the admin. It may sit
 * under a distributor (an account) or directly under the operator.
 *
 * A partner is not a group: its customers share nothing with each other.
 */
#[ORM\Entity(repositoryClass: PartnerRepository::class)]
#[ORM\Table(name: 'BPARTNERS')]
#[ORM\UniqueConstraint(name: 'uniq_partner_slug', columns: ['BSLUG'])]
#[ORM\UniqueConstraint(name: 'uniq_partner_affiliate', columns: ['BAFFILIATEREF'])]
#[ORM\Index(columns: ['BDISTRIBUTORID'], name: 'idx_partner_distributor')]
class Partner
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_PAUSED];

    public const NAME_MAX_LENGTH = 128;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'BSLUG', length: 32)]
    private string $slug;

    #[ORM\Column(name: 'BNAME', length: self::NAME_MAX_LENGTH)]
    private string $name;

    /** The distributor's account (`BUSER.BID`); null means the operator. */
    #[ORM\Column(name: 'BDISTRIBUTORID', type: 'bigint', nullable: true)]
    private ?int $distributorId = null;

    #[ORM\Column(name: 'BSTATUS', length: 16, options: ['default' => self::STATUS_ACTIVE])]
    private string $status = self::STATUS_ACTIVE;

    #[ORM\Column(name: 'BAFFILIATEREF', length: 64, nullable: true)]
    private ?string $affiliateRef = null;

    #[ORM\Column(name: 'BCREATED', type: 'bigint')]
    private int $created;

    #[ORM\Column(name: 'BUPDATED', type: 'bigint')]
    private int $updated;

    public function __construct(string $slug, string $name)
    {
        $this->slug = $slug;
        $this->name = $name;
        $this->created = time();
        $this->updated = $this->created;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
        $this->updated = time();
    }

    public function getDistributorId(): ?int
    {
        return $this->distributorId;
    }

    public function setDistributorId(?int $distributorId): void
    {
        $this->distributorId = $distributorId;
        $this->updated = time();
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
        $this->updated = time();
    }

    public function isPaused(): bool
    {
        return self::STATUS_PAUSED === $this->status;
    }

    public function getAffiliateRef(): ?string
    {
        return $this->affiliateRef;
    }

    public function setAffiliateRef(?string $affiliateRef): void
    {
        $this->affiliateRef = $affiliateRef;
        $this->updated = time();
    }

    public function getCreated(): int
    {
        return $this->created;
    }

    public function getUpdated(): int
    {
        return $this->updated;
    }
}
