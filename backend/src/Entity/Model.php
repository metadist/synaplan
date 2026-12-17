<?php

namespace App\Entity;

use App\Repository\ModelRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ModelRepository::class)]
#[ORM\Table(name: 'BMODELS')]
#[ORM\Index(columns: ['BTAG'], name: 'idx_tag')]
#[ORM\Index(columns: ['BSERVICE'], name: 'idx_service')]
#[ORM\Index(columns: ['BRETIREDON'], name: 'IDX_BMODELS_RETIREDON')]
#[ORM\UniqueConstraint(name: 'uniq_bmodels_catalogkey', columns: ['BCATALOGKEY'])]
class Model
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'BID', type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'BSERVICE', length: 32)]
    private string $service = '';

    #[ORM\Column(name: 'BNAME', length: 48)]
    private string $name = '';

    #[ORM\Column(name: 'BTAG', length: 24)]
    private string $tag = '';

    #[ORM\Column(name: 'BSELECTABLE', type: 'integer')]
    private int $selectable = 0;

    #[ORM\Column(name: 'BPROVID', length: 96)]
    private string $providerId = '';

    #[ORM\Column(name: 'BPRICEIN', type: 'float')]
    private float $priceIn = 0.0;

    #[ORM\Column(name: 'BINUNIT', length: 24)]
    private string $inUnit = 'per1M';

    #[ORM\Column(name: 'BPRICEOUT', type: 'float')]
    private float $priceOut = 0.0;

    #[ORM\Column(name: 'BOUTUNIT', length: 24)]
    private string $outUnit = 'per1M';

    #[ORM\Column(name: 'BQUALITY', type: 'float')]
    private float $quality = 7.0;

    #[ORM\Column(name: 'BRATING', type: 'float')]
    private float $rating = 0.5;

    #[ORM\Column(name: 'BISDEFAULT', type: 'integer', options: ['default' => 0])]
    private int $isDefault = 0;

    #[ORM\Column(name: 'BACTIVE', type: 'integer', options: ['default' => 1])]
    private int $active = 1;

    /** @var int Override to show this model in selection even when both prices are 0 */
    #[ORM\Column(name: 'BSHOWWHENFREE', type: 'integer', options: ['default' => 0])]
    private int $showWhenFree = 0;

    #[ORM\Column(name: 'BDESCRIPTION', type: 'text', nullable: true)]
    private ?string $description = null;

    /**
     * Date the provider retired this model, or null when it is not retired.
     *
     * This is what distinguishes an inactive row that is dead upstream from one
     * an operator switched off on purpose. Written by ModelRetirementSeeder from
     * {@see \App\Model\ModelCatalog}::RETIREMENTS, never by hand.
     */
    #[ORM\Column(name: 'BRETIREDON', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $retiredOn = null;

    /**
     * BID that replaces this retired model, or null when the provider shipped no
     * replacement (an embedding model, or a capability that simply went away).
     *
     * Deliberately a plain int and not a self-referencing association:
     * successors get retired in turn, and a foreign key would turn a future
     * retirement into a constraint failure.
     */
    #[ORM\Column(name: 'BSUCCESSORID', type: 'integer', nullable: true)]
    private ?int $successorId = null;

    /**
     * The catalog key (`service:providerId:tag`) of a row the catalog wrote,
     * null for a model an administrator added. It is the model's identity:
     * the BID differs between installs. Written by ModelSeeder only.
     */
    #[ORM\Column(name: 'BCATALOGKEY', length: 191, nullable: true)]
    private ?string $catalogKey = null;

    #[ORM\Column(name: 'BJSON', type: 'json')]
    private array $json = [];

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getService(): string
    {
        return $this->service;
    }

    public function setService(string $service): self
    {
        $this->service = $service;

        return $this;
    }

    /**
     * Case-insensitive provider (service) name check.
     *
     * The catalog stores provider names in CamelCase (e.g. 'Anthropic',
     * 'OpenAI', 'Google') while call sites historically compared against
     * lowercase literals — a mismatch that silently disabled Anthropic's
     * cache-read discount (#1313). Route every provider-name comparison
     * through this helper (or {@see ModelCatalog::normalizeProvider()}) so a
     * casing difference can never cause a silent billing/logic bug again.
     */
    public function isProvider(string $provider): bool
    {
        return 0 === strcasecmp(trim($this->service), trim($provider));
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

    public function getTag(): string
    {
        return $this->tag;
    }

    public function setTag(string $tag): self
    {
        $this->tag = $tag;

        return $this;
    }

    public function getProviderId(): string
    {
        return $this->providerId;
    }

    public function setProviderId(string $providerId): self
    {
        $this->providerId = $providerId;

        return $this;
    }

    public function getSelectable(): int
    {
        return $this->selectable;
    }

    public function setSelectable(int $selectable): self
    {
        $this->selectable = $selectable;

        return $this;
    }

    public function getPriceIn(): float
    {
        return $this->priceIn;
    }

    public function setPriceIn(float $priceIn): self
    {
        $this->priceIn = $priceIn;

        return $this;
    }

    public function getInUnit(): string
    {
        return $this->inUnit;
    }

    public function setInUnit(string $inUnit): self
    {
        $this->inUnit = $inUnit;

        return $this;
    }

    public function getPriceOut(): float
    {
        return $this->priceOut;
    }

    public function setPriceOut(float $priceOut): self
    {
        $this->priceOut = $priceOut;

        return $this;
    }

    public function getOutUnit(): string
    {
        return $this->outUnit;
    }

    public function setOutUnit(string $outUnit): self
    {
        $this->outUnit = $outUnit;

        return $this;
    }

    public function getQuality(): float
    {
        return $this->quality;
    }

    public function setQuality(float $quality): self
    {
        $this->quality = $quality;

        return $this;
    }

    public function getRating(): float
    {
        return $this->rating;
    }

    public function setRating(float $rating): self
    {
        $this->rating = $rating;

        return $this;
    }

    public function getIsDefault(): int
    {
        return $this->isDefault;
    }

    public function setIsDefault(int $isDefault): self
    {
        $this->isDefault = $isDefault;

        return $this;
    }

    public function getJson(): array
    {
        return $this->json;
    }

    public function setJson(array $json): self
    {
        $this->json = $json;

        return $this;
    }

    public function getActive(): int
    {
        return $this->active;
    }

    public function setActive(int $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function getShowWhenFree(): int
    {
        return $this->showWhenFree;
    }

    public function setShowWhenFree(int $showWhenFree): self
    {
        $this->showWhenFree = $showWhenFree;

        return $this;
    }

    /**
     * Whether this model should be hidden from user-facing selection lists.
     *
     * A model is considered "free" when both priceIn and priceOut are 0.
     * Free models are hidden unless the admin explicitly enables showWhenFree.
     */
    public function isHiddenBecauseFree(): bool
    {
        return 0.0 === $this->priceIn && 0.0 === $this->priceOut && 0 === $this->showWhenFree;
    }

    /**
     * False only when an import recorded that the gateway published no price.
     * Catalog rows, Ollama, and a price an admin typed stay known.
     */
    public function isPriceKnown(): bool
    {
        $flag = $this->json['meta']['import']['priceKnown'] ?? null;
        if (null === $flag) {
            return true;
        }

        return (bool) $flag;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /**
     * The text to show for this model: an administrator's own description
     * first, else the one the catalog seeds into the JSON. A seeded row has
     * no description column, so reading the column alone shows nothing.
     */
    public function displayDescription(): ?string
    {
        $own = trim((string) $this->description);
        if ('' !== $own) {
            return $own;
        }

        $seeded = $this->json['description'] ?? null;
        if (!\is_string($seeded) || '' === trim($seeded)) {
            return null;
        }

        return trim($seeded);
    }

    public function getRetiredOn(): ?\DateTimeImmutable
    {
        return $this->retiredOn;
    }

    public function setRetiredOn(?\DateTimeImmutable $retiredOn): self
    {
        $this->retiredOn = $retiredOn;

        return $this;
    }

    public function isRetired(): bool
    {
        return null !== $this->retiredOn;
    }

    public function getSuccessorId(): ?int
    {
        return $this->successorId;
    }

    public function setSuccessorId(?int $successorId): self
    {
        $this->successorId = $successorId;

        return $this;
    }

    /**
     * Check if this is a system model that cannot be changed by users.
     */
    public function isSystemModel(): bool
    {
        // System models haben BISDEFAULT=1 oder spezielle JSON-Flag
        return 1 === $this->isDefault || ($this->json['is_system'] ?? false);
    }

    /**
     * Get model features from JSON.
     *
     * @return array Features like ['reasoning', 'vision', etc.]
     */
    public function getFeatures(): array
    {
        return $this->json['features'] ?? [];
    }

    /**
     * Check if model has a specific feature.
     *
     * @param string $feature Feature name (e.g. 'reasoning', 'vision')
     */
    public function hasFeature(string $feature): bool
    {
        return in_array($feature, $this->getFeatures(), true);
    }

    /**
     * Get max completion tokens from JSON config (the model's technical limit).
     *
     * The ChatHandler passes this through as the output limit for authenticated
     * tiers (full model max); only ANONYMOUS is additionally clamped by a
     * plan-level cap via min(plan_limit, model_max) before reaching the provider.
     * Returns null when not configured — providers fall back to
     * ChatProviderInterface::DEFAULT_MAX_COMPLETION_TOKENS (4096).
     */
    public function getMaxTokens(): ?int
    {
        $value = $this->json['max_tokens'] ?? null;

        if (null === $value || !is_numeric($value)) {
            return null;
        }

        $intValue = (int) $value;

        return $intValue > 0 ? $intValue : null;
    }

    /**
     * Total context window (input + output tokens) from `BJSON.meta.context_window`.
     *
     * The catalog authors this per model (see ModelCatalog); `SyncModelPricesCommand`
     * refreshes it from LiteLLM. Returns null when the row carries no usable value
     * so callers can apply their own conservative fallback.
     */
    public function getContextWindowTokens(): ?int
    {
        $value = $this->json['meta']['context_window'] ?? null;

        if (null === $value || !is_numeric($value)) {
            return null;
        }

        $intValue = (int) $value;

        return $intValue > 0 ? $intValue : null;
    }

    /**
     * Provider-side output ceiling from `BJSON.meta.max_output` (falls back to
     * `max_tokens`). Null when unknown.
     */
    public function getMaxOutputTokens(): ?int
    {
        $value = $this->json['meta']['max_output'] ?? null;
        if (null !== $value && is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $this->getMaxTokens();
    }

    /**
     * Native output dimension for embedding/vectorize models.
     *
     * Read from `BJSON.meta.dimensions` (the catalog field) so the
     * embedding indexer can configure the Qdrant collection with
     * the correct vector size instead of hard-coding 1024 and silently
     * slice/zero-padding mismatched outputs (PR #853 review).
     *
     * Falls back to 1024 — the historical default for installed
     * collections — only when no metadata is present, so legacy/local
     * Ollama rows without a `meta.dimensions` field keep working.
     * Non-embedding models will return the same fallback; callers are
     * responsible for invoking this method only on `tag = vectorize`
     * rows.
     */
    public function getVectorDim(): int
    {
        $value = $this->json['meta']['dimensions'] ?? null;

        if (null === $value || !is_numeric($value)) {
            return 1024;
        }

        $intValue = (int) $value;

        return $intValue > 0 ? $intValue : 1024;
    }
}
