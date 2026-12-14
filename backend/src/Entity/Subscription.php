<?php

namespace App\Entity;

use App\Repository\SubscriptionRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: SubscriptionRepository::class)]
#[ORM\Table(name: 'BSUBSCRIPTIONS')]
#[ORM\Index(columns: ['BLEVEL'], name: 'BLEVEL')]
#[ORM\Index(columns: ['BACTIVE'], name: 'BACTIVE')]
class Subscription
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'BNAME', length: 64)]
    private string $name;

    #[ORM\Column(name: 'BLEVEL', length: 32)]
    private string $level; // A paid level of AccountLevel: EDU, CORE, PRO, LPRO, TEAM, BUSINESS

    #[ORM\Column(name: 'BPRICE_MONTHLY', type: 'decimal', precision: 10, scale: 2)]
    private string $priceMonthly;

    #[ORM\Column(name: 'BPRICE_YEARLY', type: 'decimal', precision: 10, scale: 2)]
    private string $priceYearly;

    // default literal matches MariaDB's information_schema COLUMN_DEFAULT format
    // for varchar, so doctrine:schema:validate does not flag a diff.
    #[ORM\Column(name: 'BCURRENCY', length: 3, options: ['default' => 'EUR'])]
    private string $currency = 'EUR';

    #[ORM\Column(name: 'BDESCRIPTION', type: 'text')]
    private string $description;

    #[ORM\Column(name: 'BACTIVE', type: 'boolean', options: ['default' => true])]
    private bool $active = true;

    // default literals match MariaDB's information_schema COLUMN_DEFAULT format
    // for decimal(10,2), so doctrine:schema:validate does not flag a diff.
    #[ORM\Column(name: 'BCOST_BUDGET_MONTHLY', type: 'decimal', precision: 10, scale: 2, options: ['default' => '0.00'])]
    private string $costBudgetMonthly = '0.00';

    #[ORM\Column(name: 'BCOST_BUDGET_YEARLY', type: 'decimal', precision: 10, scale: 2, options: ['default' => '0.00'])]
    private string $costBudgetYearly = '0.00';

    #[ORM\Column(name: 'BSTRIPE_MONTHLY_ID', length: 128, nullable: true)]
    private ?string $stripeMonthlyId = null;

    #[ORM\Column(name: 'BSTRIPE_YEARLY_ID', length: 128, nullable: true)]
    private ?string $stripeYearlyId = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getLevel(): string
    {
        return $this->level;
    }

    public function setLevel(string $level): self
    {
        $this->level = $level;

        return $this;
    }

    public function getPriceMonthly(): string
    {
        return $this->priceMonthly;
    }

    public function setPriceMonthly(string $priceMonthly): self
    {
        $this->priceMonthly = $priceMonthly;

        return $this;
    }

    public function getPriceYearly(): string
    {
        return $this->priceYearly;
    }

    public function setPriceYearly(string $priceYearly): self
    {
        $this->priceYearly = $priceYearly;

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): self
    {
        $this->currency = $currency;

        return $this;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setDescription(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function getStripeMonthlyId(): ?string
    {
        return $this->stripeMonthlyId;
    }

    public function setStripeMonthlyId(?string $stripeMonthlyId): self
    {
        $this->stripeMonthlyId = $stripeMonthlyId;

        return $this;
    }

    public function getStripeYearlyId(): ?string
    {
        return $this->stripeYearlyId;
    }

    public function setStripeYearlyId(?string $stripeYearlyId): self
    {
        $this->stripeYearlyId = $stripeYearlyId;

        return $this;
    }

    public function getCostBudgetMonthly(): string
    {
        return $this->costBudgetMonthly;
    }

    public function setCostBudgetMonthly(string $costBudgetMonthly): self
    {
        $this->costBudgetMonthly = $costBudgetMonthly;

        return $this;
    }

    public function getCostBudgetYearly(): string
    {
        return $this->costBudgetYearly;
    }

    public function setCostBudgetYearly(string $costBudgetYearly): self
    {
        $this->costBudgetYearly = $costBudgetYearly;

        return $this;
    }
}
