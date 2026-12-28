<?php

declare(strict_types=1);

namespace App\Command;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Catalog\ProviderPricing;
use App\AI\Service\ModelPriceReferences;
use App\Entity\Model;
use App\Entity\ModelPriceHistory;
use App\Model\CatalogPriceOwnership;
use App\Model\ModelCatalog;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Usage\CachePriceResolver;
use App\Service\Usage\CostCalculationService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:sync-model-prices',
    description: 'Sync model prices from LiteLLM pricing database',
)]
class SyncModelPricesCommand extends Command
{
    /**
     * Exit code returned when --fail-on-drift is set and price drift was
     * detected — either a per-token price, a same-mode non-per-token price
     * (a headline rate or a single resolution tier), or a cache-read /
     * cache-write / long-context tier rate that differs from LiteLLM.
     * Distinct from Command::FAILURE (1, generic error) so CI can tell
     * "provider prices moved" apart from "the command itself broke".
     *
     * A drift is a signal to verify, not a value to copy: LiteLLM has carried
     * wrong numbers for weeks (Veo 3.1 Fast, Jina rerank). Deviations that were
     * checked against the official page and found to be LiteLLM's error are
     * recorded in ModelCatalog::LITELLM_DEVIATIONS and no longer count.
     */
    private const EXIT_DRIFT_DETECTED = 2;

    /**
     * Absolute tolerance for per-token USD/1M compares (in/out and cache/tier).
     */
    private const TOKEN_PRICE_EPSILON = 0.000001;

    /**
     * Pricing mode reported for LiteLLM `rerank` entries that bill per request
     * (`input_cost_per_query`, Cohere). Billing has no such mode, so a catalog
     * row can never carry it and the entry always lands in the structural
     * mode-mismatch bucket — visible, never counted as drift.
     */
    private const MODE_PER_REQUEST = 'per_request';

    /**
     * LiteLLM key prefix for a per-second rate that applies to one resolution
     * tier only, e.g. `output_cost_per_second_1080p` / `_4k`. The suffix is the
     * lowercased tier name, which is how it maps onto our own
     * `json.resolution_prices` keys ('720p', '1080p', '4K').
     */
    private const RESOLUTION_TIER_PREFIX = 'output_cost_per_second_';

    /**
     * `litellm_provider` values that legitimately belong to a rerank or
     * embedding plug vendor, gating the bare-id match below. The AI providers'
     * vendors come from their descriptors ({@see ProviderPricing::$bareMatchVendors});
     * Cohere and Jina are plugs, not providers, so they stay here.
     *
     * A gateway resells an upstream model under the upstream's own id, so
     * A2Agent's `deepseek-v4-pro` collides with LiteLLM's top-level
     * `deepseek-v4-pro` — DeepSeek's first-party rate, a different product sold
     * at a different price. Comparing them reads as drift on a correctly priced
     * row, so a bare id only counts when LiteLLM attributes it to our own
     * vendor. A service with no vendors never matches bare and lands in the
     * `unmatched` bucket for manual verification, which is where gateways belong.
     *
     * @var array<string, list<string>>
     */
    private const PLUG_BARE_MATCH_VENDORS = [
        'cohere' => ['cohere'],
        'jina' => ['jina_ai', 'jina'],
    ];

    /**
     * @var array<string, array{
     *     litellm_in?: float,
     *     litellm_out?: float,
     *     litellm_cache_read?: float,
     *     litellm_cache_write?: float,
     *     litellm_cache_write_1h?: float,
     *     litellm_in_above?: float,
     *     litellm_out_above?: float,
     *     litellm_cache_read_above?: float,
     *     source: string,
     *     verifiedOn: string,
     *     reason: string
     * }>
     */
    private readonly array $litellmDeviations;

    private readonly ProviderCatalog $catalog;

    /**
     * $litellmDeviations replaces ModelCatalog::LITELLM_DEVIATIONS; only tests
     * pass it, so they never depend on the live registry.
     *
     * @param array<string, array{
     *     litellm_in?: float,
     *     litellm_out?: float,
     *     litellm_cache_read?: float,
     *     litellm_cache_write?: float,
     *     litellm_cache_write_1h?: float,
     *     litellm_in_above?: float,
     *     litellm_out_above?: float,
     *     litellm_cache_read_above?: float,
     *     source: string,
     *     verifiedOn: string,
     *     reason: string
     * }>|null $litellmDeviations
     */
    public function __construct(
        private ModelPriceReferences $priceReferences,
        private ModelRepository $modelRepository,
        private ModelPriceHistoryRepository $priceHistoryRepository,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        ?array $litellmDeviations = null,
        private CachePriceResolver $cachePriceResolver = new CachePriceResolver(),
        ?ProviderCatalog $catalog = null,
    ) {
        parent::__construct();
        $this->litellmDeviations = $litellmDeviations ?? ModelCatalog::litellmDeviations();
        $this->catalog = $catalog ?? ProviderCatalog::builtIn();
    }

    /** How a service is looked up in the LiteLLM list; the default for a service no descriptor names. */
    private function pricing(string $service): ProviderPricing
    {
        return $this->catalog->find($service)->pricing ?? ProviderPricing::byServiceName();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show changes without applying, and compare the rows LiteLLM does not carry with the provider\'s own public price list where there is one')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Override admin-set prices')
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, 'Only sync a specific provider')
            ->addOption('fail-on-drift', null, InputOption::VALUE_NONE, 'Exit with code 2 if any price drift is detected — per-token, same-mode non-per-token including resolution tiers, or cache/long-context rates (for the scheduled CI drift check; use with --dry-run)');
    }

    /**
     * A retired row is not compared: its calls go to its successor, so its
     * price is never billed and a drift on it is nothing to verify (#3332).
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $force = (bool) $input->getOption('force');
        $failOnDrift = (bool) $input->getOption('fail-on-drift');
        $providerFilter = $input->getOption('provider');

        $io->title('Syncing model prices from LiteLLM');

        try {
            $litellmData = $this->priceReferences->litellm();
        } catch (\Exception $e) {
            $io->error('Failed to fetch LiteLLM prices: '.$e->getMessage());
            $this->logger->error('Price sync failed: could not fetch LiteLLM data', ['error' => $e->getMessage()]);

            return Command::FAILURE;
        }

        $lists = $dryRun ? $this->priceReferences->providerLists() : ['entries' => [], 'services' => [], 'notLoaded' => []];
        $io->info(sprintf('Loaded %d models from LiteLLM, %d from the providers\' own lists', count($litellmData), count($lists['entries'])));
        $litellmData += $lists['entries'];

        $dbModels = $this->modelRepository->findAll();
        $rows = 0;
        $updated = 0;
        $unchanged = 0;
        $skipped = 0;
        $nullPriceSkipped = 0;
        $modeMismatch = 0;
        $nonTokenDrift = 0;
        $cacheTierDrift = 0;
        $knownDeviation = 0;
        $pricePinned = 0;
        $notMatched = 0;
        $unmatchedList = [];
        $delistedList = [];
        $nullPriceList = [];
        $modeMismatchList = [];
        $nonTokenDriftList = [];
        $cacheTierDriftList = [];
        $knownDeviationList = [];
        $pricePinnedList = [];
        $obsoleteDeviationList = [];

        foreach ($dbModels as $model) {
            $service = $model->getService();

            if ($providerFilter && strtolower($service) !== strtolower($providerFilter)) {
                continue;
            }

            if (!$this->pricing($service)->synced || $model->isRetired()) {
                continue;
            }

            ++$rows;
            $litellmKey = $this->findLiteLLMKey($model, $litellmData);
            if (!$litellmKey) {
                ++$notMatched;
                $line = $this->describeUnmatched($model, $service, $litellmData);
                if (ModelPriceReferences::shouldBeListed($service, $model->getProviderId(), $lists['services'])) {
                    $delistedList[] = $line.' — not on the provider\'s own price list';
                } else {
                    $unmatchedList[] = $line;
                }
                continue;
            }

            $litellmModel = $litellmData[$litellmKey];
            $pricing = $this->extractPricing($litellmModel);

            $currentMode = $model->getJson()['pricing_mode'] ?? 'per_token';
            $newMode = $pricing['pricing_mode'];

            // Case 1 — mode mismatch (reclassification). LiteLLM derives its own
            // billing mode, which can structurally disagree with a deliberately-set
            // catalog mode (e.g. gpt-image is per_image here but per_token upstream
            // because LiteLLM counts the prompt tokens). The two numbers measure
            // different things, so they can never be compared and applying the change
            // would corrupt a correct price. Reported for human awareness but NOT
            // counted as drift — the mismatch is permanent, so failing CI on it would
            // just go red forever. Never written, not overridable by --force.
            if ($currentMode !== $newMode) {
                ++$modeMismatch;
                $modeMismatchList[] = sprintf(
                    '%s/%s (ID %d) — catalog=%s, litellm=%s',
                    $service,
                    $model->getProviderId(),
                    $model->getId(),
                    $currentMode,
                    $newMode,
                );
                continue;
            }

            // Known deviation — a human already verified this row against the
            // official page and found LiteLLM wrong (ModelCatalog::LITELLM_DEVIATIONS).
            // In/out pins silence exactly that pair; optional cache/tier pins are
            // applied later per dimension. LiteLLM moving to our rate makes an
            // entry obsolete; a third value is fresh drift.
            $deviation = $this->litellmDeviations[ModelCatalog::litellmDeviationKey($service, $model->getProviderId())] ?? null;
            $inOutVerdict = null;
            if (null !== $deviation && $this->hasInOutPins($deviation)) {
                $inOutVerdict = $this->deviationVerdict($deviation, $pricing, $this->pricesInLiteLLMUnits($model, $currentMode));

                if ('pinned' === $inOutVerdict) {
                    ++$knownDeviation;
                    $knownDeviationList[] = sprintf(
                        '%s/%s (ID %d) — catalog keeps in=%.6f out=%.6f, LiteLLM says in=%.6f out=%.6f | verified %s against %s | %s',
                        $service,
                        $model->getProviderId(),
                        $model->getId(),
                        $model->getPriceIn(),
                        $model->getPriceOut(),
                        $pricing['price_in'],
                        $pricing['price_out'],
                        $deviation['verifiedOn'],
                        $deviation['source'],
                        $deviation['reason'],
                    );
                } elseif ('obsolete' === $inOutVerdict) {
                    $obsoleteDeviationList[] = sprintf(
                        '%s/%s (ID %d) — LiteLLM now agrees with the catalog (in=%.6f out=%.6f); delete the LITELLM_DEVIATIONS entry',
                        $service,
                        $model->getProviderId(),
                        $model->getId(),
                        $pricing['price_in'],
                        $pricing['price_out'],
                    );
                }
            }

            // Case 2 — same non-per-token mode on both sides (per_second, per_image,
            // per_character, per_request). Media rows have no cache/tier check.
            if ('per_token' !== $currentMode) {
                if ('pinned' === $inOutVerdict) {
                    continue;
                }
                if ('obsolete' === $inOutVerdict) {
                    ++$unchanged;
                    continue;
                }

                $tierDrift = $this->driftedResolutionTiers($model, $pricing);

                if ($this->nonTokenPriceDrifted($model, $pricing) || [] !== $tierDrift) {
                    ++$nonTokenDrift;
                    $entry = sprintf(
                        '%s/%s (ID %d, %s) — DB: in=%.8f/%s out=%.8f/%s | LiteLLM: in=%.8f out=%.8f (per unit)',
                        $service,
                        $model->getProviderId(),
                        $model->getId(),
                        $currentMode,
                        $model->getPriceIn(),
                        $model->getInUnit(),
                        $model->getPriceOut(),
                        $model->getOutUnit(),
                        $pricing['price_in'],
                        $pricing['price_out'],
                    );

                    if ([] !== $tierDrift) {
                        $entry .= sprintf(' | resolution tiers: %s', implode(', ', $tierDrift));
                    }

                    $nonTokenDriftList[] = $entry.$this->sourceSuffix($litellmModel);
                } else {
                    ++$unchanged;
                }
                continue;
            }

            // Case 3 — per_token on both sides: the sync may write (below). A
            // cache or tier difference alone is reported, never written.
            if ($this->isNullPriceRisk($model, $pricing['price_in'], $pricing['price_out'])) {
                ++$nullPriceSkipped;
                $nullPriceList[] = sprintf(
                    '%s/%s (ID %d) — DB: in=%.2f out=%.2f',
                    $service,
                    $model->getProviderId(),
                    $model->getId(),
                    $model->getPriceIn(),
                    $model->getPriceOut(),
                );
                $this->logger->warning('Price sync: null-price protection triggered', [
                    'model' => $model->getProviderId(),
                    'db_price_in' => $model->getPriceIn(),
                    'litellm_price_in' => $pricing['price_in'],
                ]);
                continue;
            }

            $cacheResult = $this->collectCacheAndTierDrift($model, $litellmModel, $deviation);
            foreach ($cacheResult['known'] as $line) {
                ++$knownDeviation;
                $knownDeviationList[] = $line;
            }
            foreach ($cacheResult['obsolete'] as $line) {
                $obsoleteDeviationList[] = $line;
            }
            foreach ($cacheResult['drift'] as $line) {
                ++$cacheTierDrift;
                $cacheTierDriftList[] = $line;
            }

            $inOutSilenced = 'pinned' === $inOutVerdict || 'obsolete' === $inOutVerdict;
            $priceChanged = !$inOutSilenced && (
                abs($model->getPriceIn() - $pricing['price_in']) > self::TOKEN_PRICE_EPSILON
                || abs($model->getPriceOut() - $pricing['price_out']) > self::TOKEN_PRICE_EPSILON
            );

            $catalogRow = $this->catalogRowFor($model);

            // A catalog `pricePinned` row is a deliberate override. LiteLLM is
            // reported and never written, same as an admin price, so the next
            // seed can put the catalog price back.
            if (CatalogPriceOwnership::isPricePinned($catalogRow)) {
                if ($priceChanged) {
                    ++$pricePinned;
                    $pricePinnedList[] = sprintf(
                        '%s/%s (ID %d) — catalog price is pinned, LiteLLM in=%.6f out=%.6f was not written',
                        $service,
                        $model->getProviderId(),
                        $model->getId(),
                        $pricing['price_in'],
                        $pricing['price_out'],
                    );
                } else {
                    ++$unchanged;
                }
                continue;
            }

            if ($priceChanged) {
                if (!$force) {
                    $currentHistory = $this->priceHistoryRepository->findCurrentPrice($model);
                    if ($currentHistory && 'admin' === $currentHistory->getSource()) {
                        ++$skipped;
                        continue;
                    }
                }

                if ($dryRun) {
                    $io->text(sprintf(
                        '[DRY-RUN] %s (%s): in %.6f -> %.6f, out %.6f -> %.6f%s',
                        $model->getProviderId(),
                        $pricing['in_unit'],
                        $model->getPriceIn(),
                        $pricing['price_in'],
                        $model->getPriceOut(),
                        $pricing['price_out'],
                        $this->sourceSuffix($litellmModel),
                    ));
                    ++$updated;
                } else {
                    $this->updateModelPrice($model, $pricing, $catalogRow, $deviation);
                    ++$updated;

                    $io->text(sprintf(
                        'Updated %s (%s): in %.6f -> %.6f, out %.6f -> %.6f',
                        $model->getProviderId(),
                        $pricing['in_unit'],
                        $model->getPriceIn(),
                        $pricing['price_in'],
                        $model->getPriceOut(),
                        $pricing['price_out'],
                    ));
                }
            } elseif ([] === $cacheResult['drift']
                && [] === $cacheResult['known']
                && 'pinned' !== $inOutVerdict) {
                if (!$dryRun) {
                    $this->adoptSyncedRow($model, $catalogRow);
                }
                ++$unchanged;
            }
        }

        if (!$dryRun) {
            $this->em->flush();
        }

        // Section titles are matched by .github/workflows/price-drift.yml to cut
        // the "act on this" part out of the report — rename them there too.
        $this->reportSection($io, 'Price list not loaded — its rows are under "Unmatched"', $lists['notLoaded']);
        $this->reportSection($io, 'Not on the provider\'s own price list — check whether it still serves the model', $delistedList);
        $this->reportSection($io, 'Null-price protected', $nullPriceList);
        $this->reportSection($io, 'Non-per-token price drift — verify & update ModelCatalog.php', $nonTokenDriftList);
        $this->reportSection($io, 'Cache / long-context price drift', $cacheTierDriftList);
        $this->reportSection($io, 'Known LiteLLM deviations — catalog keeps the verified official rate, not drift', $knownDeviationList);
        $this->reportSection($io, 'Catalog price pinned — LiteLLM was not written', $pricePinnedList);
        $this->reportSection($io, 'Obsolete LiteLLM deviations — LiteLLM now agrees, remove the registry entry', $obsoleteDeviationList);
        $this->reportSection($io, 'Pricing-mode mismatch — structural, manual only', $modeMismatchList);
        $this->reportSection($io, 'Unmatched — no reference price, verify manually', $unmatchedList);

        // The workflow reads the two numbers for its Discord title, so a green
        // run says how much of the catalog it did not look at.
        $io->text(sprintf(
            'Compared %d of %d model prices; %d have no reference price, %d are billed in another unit.',
            $rows - $notMatched - $nullPriceSkipped - $modeMismatch,
            $rows,
            $notMatched + $nullPriceSkipped,
            $modeMismatch,
        ));

        $totalDrift = $updated + $nonTokenDrift + $cacheTierDrift;

        // "unmatched" must stay the last word: the workflow reads the wrapped
        // summary block up to the line containing it.
        $io->success(sprintf(
            'Price sync complete: %d updated, %d non-per-token drift, %d cache/tier drift, %d unchanged, %d skipped (admin), %d price-pinned, %d mode-mismatch, %d null-price protected, %d known-deviation, %d unmatched',
            $updated,
            $nonTokenDrift,
            $cacheTierDrift,
            $unchanged,
            $skipped,
            $pricePinned,
            $modeMismatch,
            $nullPriceSkipped,
            $knownDeviation,
            $notMatched,
        ));

        $this->logger->info('Price sync completed', [
            'updated' => $updated,
            'non_token_drift' => $nonTokenDrift,
            'cache_tier_drift' => $cacheTierDrift,
            'unchanged' => $unchanged,
            'skipped' => $skipped,
            'mode_mismatch' => $modeMismatch,
            'null_price_skipped' => $nullPriceSkipped,
            'price_pinned' => $pricePinned,
            'known_deviation' => $knownDeviation,
            'not_matched' => $notMatched,
            'dry_run' => $dryRun,
        ]);

        if ($failOnDrift && $totalDrift > 0) {
            $io->warning(sprintf(
                'Price drift detected: %d per-token model(s) + %d non-per-token model(s) + %d cache/tier finding(s) differ from their reference price. This is a signal to verify, not a value to copy: check each model against the official provider page (the "source" URL above is a starting point), then either correct ModelCatalog.php or record a LiteLLM error in ModelCatalog::LITELLM_DEVIATIONS. Procedure: docs/PRICE_DRIFT_PROCEDURE.md.',
                $updated,
                $nonTokenDrift,
                $cacheTierDrift,
            ));

            return self::EXIT_DRIFT_DETECTED;
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $lines
     */
    private function reportSection(SymfonyStyle $io, string $title, array $lines): void
    {
        if ([] !== $lines) {
            $io->section(sprintf('%s (%d)', $title, count($lines)));
            $io->listing($lines);
        }
    }

    /**
     * Detects a price change for a non-per-token model whose catalog mode matches
     * LiteLLM's. Both sides are normalised to a single billable unit (per second /
     * image / character) via the same converter billing uses, then compared with a
     * relative tolerance — per-second rates are tiny (~3e-5), so an absolute epsilon
     * would flag float noise as drift.
     *
     * On a row with `json.resolution_prices` the headline `priceOut` is NOT
     * compared. Billing charges from the tier table, and the headline is only its
     * fallback, so the tiers are what {@see driftedResolutionTiers} checks one by
     * one. The two sides also author the headline differently — LiteLLM's base
     * rate is its cheapest tier, while the catalog sets the headline to whatever
     * a default render costs (xAI Grok Imagine: 720p) — so comparing them flagged
     * two correctly priced rows as drift (#1772). ModelCatalogTest pins the
     * headline to one of the row's own tiers, so the fallback stays a real rate.
     *
     * @param array{pricing_mode: string, price_in: float, price_out: float, in_unit: string, out_unit: string, cache_price_in: float, mode_prices: array<string, float>} $pricing
     */
    private function nonTokenPriceDrifted(Model $model, array $pricing): bool
    {
        $dbIn = CostCalculationService::normaliseToPerUnit($model->getPriceIn(), $model->getInUnit());

        if ($this->pricesDiffer($dbIn, $pricing['price_in'])) {
            return true;
        }

        if ($this->hasResolutionTiers($model, $pricing)) {
            return false;
        }

        $dbOut = CostCalculationService::normaliseToPerUnit($model->getPriceOut(), $model->getOutUnit());

        return $this->pricesDiffer($dbOut, $pricing['price_out']);
    }

    /**
     * @param array{pricing_mode: string, price_in: float, price_out: float, in_unit: string, out_unit: string, cache_price_in: float, mode_prices: array<string, float>} $pricing
     */
    private function hasResolutionTiers(Model $model, array $pricing): bool
    {
        return 'per_second' === $pricing['pricing_mode']
            && is_array($model->getJson()['resolution_prices'] ?? null);
    }

    /**
     * @param array{
     *     litellm_in?: float,
     *     litellm_out?: float,
     *     litellm_cache_read?: float,
     *     litellm_cache_write?: float,
     *     litellm_cache_write_1h?: float,
     *     litellm_in_above?: float,
     *     litellm_out_above?: float,
     *     litellm_cache_read_above?: float,
     *     source: string,
     *     verifiedOn: string,
     *     reason: string
     * } $deviation
     */
    private function hasInOutPins(array $deviation): bool
    {
        return isset($deviation['litellm_in'], $deviation['litellm_out']);
    }

    /**
     * Detects cache-read / cache-write / long-context drift for a matched per_token
     * row. Compares the effective rates billing charges (via CachePriceResolver),
     * not only authored JSON keys — so a missing Anthropic override that falls
     * back to 0.1x is flagged when LiteLLM says 0.05x.
     *
     * Never writes. Dimension pins in $deviation silence exactly that LiteLLM
     * value; obsolete pins are reported for deletion.
     *
     * @param array<string, mixed> $litellmModel
     * @param array{
     *     litellm_in?: float,
     *     litellm_out?: float,
     *     litellm_cache_read?: float,
     *     litellm_cache_write?: float,
     *     litellm_cache_write_1h?: float,
     *     litellm_in_above?: float,
     *     litellm_out_above?: float,
     *     litellm_cache_read_above?: float,
     *     source: string,
     *     verifiedOn: string,
     *     reason: string
     * }|null $deviation
     *
     * @return array{drift: list<string>, known: list<string>, obsolete: list<string>}
     */
    private function collectCacheAndTierDrift(Model $model, array $litellmModel, ?array $deviation): array
    {
        $drift = [];
        $known = [];
        $obsolete = [];
        $label = sprintf('%s/%s (ID %d)', $model->getService(), $model->getProviderId(), $model->getId());
        $source = $this->sourceSuffix($litellmModel);
        $provider = ModelCatalog::normalizeProvider($model->getService());

        $llCacheRead = $this->extractPricePerMillion($litellmModel, 'cache_read_input_token_cost');
        if ($llCacheRead > 0.0) {
            $effective = $this->cachePriceResolver->effectiveCacheReadPer1M($model);
            $how = $effective['authored']
                ? 'authored'
                : sprintf('fallback %sx', $this->formatMultiplierLabel($effective['discount']));
            $this->classifyDimension(
                pinned: isset($deviation['litellm_cache_read']) ? (float) $deviation['litellm_cache_read'] : null,
                ours: $effective['rate'],
                litellm: $llCacheRead,
                driftLine: sprintf('%s — cache read: catalog %.6f (effective, %s) vs litellm %.6f%s', $label, $effective['rate'], $how, $llCacheRead, $source),
                knownLine: sprintf(
                    '%s — cache read: catalog keeps %.6f, LiteLLM says %.6f | verified %s against %s | %s',
                    $label,
                    $effective['rate'],
                    $llCacheRead,
                    $deviation['verifiedOn'] ?? '',
                    $deviation['source'] ?? '',
                    $deviation['reason'] ?? '',
                ),
                obsoleteLine: sprintf('%s — LiteLLM now agrees on cache read (%.6f); remove litellm_cache_read from LITELLM_DEVIATIONS', $label, $llCacheRead),
                drift: $drift,
                known: $known,
                obsolete: $obsolete,
            );
        }

        $llCacheWrite = $this->extractPricePerMillion($litellmModel, 'cache_creation_input_token_cost');
        if ($llCacheWrite > 0.0) {
            $ours = $this->cachePriceResolver->effectiveCacheWritePer1M($model);
            $mult = $this->cachePriceResolver->cacheWriteMultiplier($provider, $model);
            $this->classifyDimension(
                pinned: isset($deviation['litellm_cache_write']) ? (float) $deviation['litellm_cache_write'] : null,
                ours: $ours,
                litellm: $llCacheWrite,
                driftLine: sprintf(
                    '%s — cache write: catalog %.6f (effective, %sx) vs litellm %.6f%s',
                    $label,
                    $ours,
                    $this->formatMultiplierLabel($mult),
                    $llCacheWrite,
                    $source,
                ),
                knownLine: sprintf(
                    '%s — cache write: catalog keeps %.6f, LiteLLM says %.6f | verified %s against %s | %s',
                    $label,
                    $ours,
                    $llCacheWrite,
                    $deviation['verifiedOn'] ?? '',
                    $deviation['source'] ?? '',
                    $deviation['reason'] ?? '',
                ),
                obsoleteLine: sprintf('%s — LiteLLM now agrees on cache write (%.6f); remove litellm_cache_write from LITELLM_DEVIATIONS', $label, $llCacheWrite),
                drift: $drift,
                known: $known,
                obsolete: $obsolete,
            );
        }

        $llCacheWrite1h = $this->extractPricePerMillion($litellmModel, 'cache_creation_input_token_cost_above_1hr');
        if ($llCacheWrite1h > 0.0 && 'anthropic' === $provider) {
            $ours = $this->cachePriceResolver->effectiveCacheWrite1hPer1M($model);
            $mult = $this->cachePriceResolver->cacheWriteMultiplier1h($provider);
            $this->classifyDimension(
                pinned: isset($deviation['litellm_cache_write_1h']) ? (float) $deviation['litellm_cache_write_1h'] : null,
                ours: $ours,
                litellm: $llCacheWrite1h,
                driftLine: sprintf(
                    '%s — cache write 1h: catalog %.6f (effective, %sx) vs litellm %.6f%s',
                    $label,
                    $ours,
                    $this->formatMultiplierLabel($mult),
                    $llCacheWrite1h,
                    $source,
                ),
                knownLine: sprintf(
                    '%s — cache write 1h: catalog keeps %.6f, LiteLLM says %.6f | verified %s against %s | %s',
                    $label,
                    $ours,
                    $llCacheWrite1h,
                    $deviation['verifiedOn'] ?? '',
                    $deviation['source'] ?? '',
                    $deviation['reason'] ?? '',
                ),
                obsoleteLine: sprintf('%s — LiteLLM now agrees on cache write 1h (%.6f); remove litellm_cache_write_1h from LITELLM_DEVIATIONS', $label, $llCacheWrite1h),
                drift: $drift,
                known: $known,
                obsolete: $obsolete,
            );
        }

        $tier = ModelCatalog::contextPricing($model->getProviderId());
        if (null !== $tier) {
            $suffix = $this->contextTierFieldSuffix($tier['threshold_tokens']);
            /** @var array<string, array{ll_key: string, pin: string, label: string}> $tierDims */
            $tierDims = [
                'price_in_above' => [
                    'll_key' => 'input_cost_per_token_'.$suffix,
                    'pin' => 'litellm_in_above',
                    'label' => sprintf('long-context in (%s)', $suffix),
                ],
                'price_out_above' => [
                    'll_key' => 'output_cost_per_token_'.$suffix,
                    'pin' => 'litellm_out_above',
                    'label' => sprintf('long-context out (%s)', $suffix),
                ],
            ];
            if (isset($tier['cache_price_in_above'])) {
                $tierDims['cache_price_in_above'] = [
                    'll_key' => 'cache_read_input_token_cost_'.$suffix,
                    'pin' => 'litellm_cache_read_above',
                    'label' => sprintf('long-context cache read (%s)', $suffix),
                ];
            }

            foreach ($tierDims as $catalogKey => $meta) {
                $ll = $this->extractPricePerMillion($litellmModel, $meta['ll_key']);
                if ($ll <= 0.0) {
                    // Catalog tier LiteLLM lacks is informational only — not drift.
                    continue;
                }
                $ours = (float) $tier[$catalogKey];
                $pinKey = $meta['pin'];
                $this->classifyDimension(
                    pinned: isset($deviation[$pinKey]) ? (float) $deviation[$pinKey] : null,
                    ours: $ours,
                    litellm: $ll,
                    driftLine: sprintf('%s — %s: catalog %.6f vs litellm %.6f%s', $label, $meta['label'], $ours, $ll, $source),
                    knownLine: sprintf(
                        '%s — %s: catalog keeps %.6f, LiteLLM says %.6f | verified %s against %s | %s',
                        $label,
                        $meta['label'],
                        $ours,
                        $ll,
                        $deviation['verifiedOn'] ?? '',
                        $deviation['source'] ?? '',
                        $deviation['reason'] ?? '',
                    ),
                    obsoleteLine: sprintf(
                        '%s — LiteLLM now agrees on %s (%.6f); remove %s from LITELLM_DEVIATIONS',
                        $label,
                        $meta['label'],
                        $ll,
                        $pinKey,
                    ),
                    drift: $drift,
                    known: $known,
                    obsolete: $obsolete,
                );
            }
        } elseif ($this->litellmHasContextTier($litellmModel) && !ModelCatalog::isFullyRetired($model->getProviderId())) {
            $drift[] = sprintf(
                '%s — missing long-context tier (LiteLLM has above_Nk, catalog none)%s',
                $label,
                $source,
            );
        }

        return ['drift' => $drift, 'known' => $known, 'obsolete' => $obsolete];
    }

    /**
     * @param list<string> $drift
     * @param list<string> $known
     * @param list<string> $obsolete
     */
    private function classifyDimension(
        ?float $pinned,
        float $ours,
        float $litellm,
        string $driftLine,
        string $knownLine,
        string $obsoleteLine,
        array &$drift,
        array &$known,
        array &$obsolete,
    ): void {
        if (null !== $pinned) {
            if (!$this->tokenPricesDiffer($litellm, $pinned)) {
                $known[] = $knownLine;

                return;
            }
            if (!$this->tokenPricesDiffer($litellm, $ours)) {
                $obsolete[] = $obsoleteLine;

                return;
            }
        }

        if ($this->tokenPricesDiffer($ours, $litellm)) {
            $drift[] = $driftLine;
        }
    }

    private function tokenPricesDiffer(float $a, float $b): bool
    {
        return abs($a - $b) > self::TOKEN_PRICE_EPSILON;
    }

    private function formatMultiplierLabel(float $value): string
    {
        $formatted = rtrim(rtrim(sprintf('%.4f', $value), '0'), '.');

        return '' === $formatted ? '0' : $formatted;
    }

    /** 200000 → above_200k_tokens; 272000 → above_272k_tokens. */
    private function contextTierFieldSuffix(int $thresholdTokens): string
    {
        return sprintf('above_%dk_tokens', intdiv($thresholdTokens, 1000));
    }

    /**
     * True when LiteLLM publishes a long-context above_Nk input/output/cache-read
     * tier we sell (ignores _flex / _priority / _batches variants).
     *
     * @param array<string, mixed> $litellmModel
     */
    private function litellmHasContextTier(array $litellmModel): bool
    {
        foreach ($litellmModel as $key => $value) {
            if (!is_numeric($value) || (float) $value <= 0.0) {
                continue;
            }
            if (str_contains($key, '_flex') || str_contains($key, '_priority') || str_contains($key, '_batches')) {
                continue;
            }
            if (1 === preg_match('/^(?:input|output)_cost_per_token_above_\d+k_tokens$/', $key)
                || 1 === preg_match('/^cache_read_input_token_cost_above_\d+k_tokens$/', $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Classifies LiteLLM's current value against a recorded deviation.
     *
     *  - `pinned`:   LiteLLM still says exactly what the entry recorded — the
     *                verified LiteLLM error persists, nothing to do.
     *  - `obsolete`: LiteLLM now matches the catalog — upstream fixed it, the
     *                entry only adds noise and must be deleted.
     *  - `moved`:    LiteLLM changed to a third value — nobody has verified that
     *                one, so it is ordinary drift.
     *
     * Both prices are pinned when present, never just one, so an entry can only
     * ever silence the exact pair a human looked at. $ours is the catalog in/out
     * pair in the same unit as $pricing ({@see pricesInLiteLLMUnits}).
     *
     * @param array{litellm_in: float, litellm_out: float, source: string, verifiedOn: string, reason: string}                                                            $deviation
     * @param array{pricing_mode: string, price_in: float, price_out: float, in_unit: string, out_unit: string, cache_price_in: float, mode_prices: array<string, float>} $pricing
     * @param array{0: float, 1: float}                                                                                                                                   $ours
     *
     * @return 'pinned'|'obsolete'|'moved'
     */
    private function deviationVerdict(array $deviation, array $pricing, array $ours): string
    {
        if (!$this->pricesDiffer($pricing['price_in'], $deviation['litellm_in'])
            && !$this->pricesDiffer($pricing['price_out'], $deviation['litellm_out'])) {
            return 'pinned';
        }

        if (!$this->pricesDiffer($pricing['price_in'], $ours[0])
            && !$this->pricesDiffer($pricing['price_out'], $ours[1])) {
            return 'obsolete';
        }

        return 'moved';
    }

    /**
     * The catalog's in/out price in the unit the LiteLLM comparison uses: per 1M
     * tokens for per_token rows (the same assumption the per-token compare makes),
     * per billable unit for media rows.
     *
     * @return array{0: float, 1: float}
     */
    private function pricesInLiteLLMUnits(Model $model, string $pricingMode): array
    {
        if ('per_token' === $pricingMode) {
            return [$model->getPriceIn(), $model->getPriceOut()];
        }

        return [
            CostCalculationService::normaliseToPerUnit($model->getPriceIn(), $model->getInUnit()),
            CostCalculationService::normaliseToPerUnit($model->getPriceOut(), $model->getOutUnit()),
        ];
    }

    /**
     * LiteLLM records where it took a price from (`source`). Printed next to every
     * flagged model so the person verifying starts at the provider's own page
     * instead of searching for it — and so this repo never has to maintain a
     * list of price URLs that go stale.
     *
     * @param array<string, mixed> $litellmModel
     */
    private function sourceSuffix(array $litellmModel): string
    {
        $source = $litellmModel['source'] ?? null;

        return is_string($source) && '' !== $source ? ' | source: '.$source : '';
    }

    /**
     * Compares a resolution-tiered per-second row against LiteLLM tier by tier.
     *
     * `priceOut` only carries the headline rate (the base tier), so comparing it
     * alone is blind to a provider repricing 1080p or 4K on its own — and blind
     * to our own tiers drifting apart from the headline. We therefore walk
     * `json.resolution_prices`, the table billing actually charges from
     * ({@see CostCalculationService::lookupResolutionPrice}), and resolve each
     * tier's upstream rate from `output_cost_per_second_<tier>`. LiteLLM only
     * publishes that key for tiers priced above its base rate, so an absent key
     * means "bills at the base rate" rather than "unknown".
     *
     * @param array{pricing_mode: string, price_in: float, price_out: float, in_unit: string, out_unit: string, cache_price_in: float, mode_prices: array<string, float>} $pricing
     *
     * @return list<string> human-readable "<tier>: <ours> vs <theirs>" entries, empty when every tier agrees
     */
    private function driftedResolutionTiers(Model $model, array $pricing): array
    {
        if ('per_second' !== $pricing['pricing_mode']) {
            return [];
        }

        $catalogTiers = $model->getJson()['resolution_prices'] ?? null;
        if (!is_array($catalogTiers)) {
            return [];
        }

        $drifted = [];

        foreach ($catalogTiers as $tier => $catalogPrice) {
            if (!is_numeric($catalogPrice)) {
                continue;
            }

            $upstream = $pricing['mode_prices'][self::RESOLUTION_TIER_PREFIX.strtolower((string) $tier)]
                ?? $pricing['price_out'];

            if ($this->pricesDiffer((float) $catalogPrice, $upstream)) {
                $drifted[] = sprintf('%s: %.8f vs %.8f', $tier, (float) $catalogPrice, $upstream);
            }
        }

        return $drifted;
    }

    /**
     * True when two per-unit prices differ beyond a 0.1% relative tolerance (with a
     * tiny absolute floor for the zero case).
     */
    private function pricesDiffer(float $a, float $b): bool
    {
        $scale = max(abs($a), abs($b));

        return abs($a - $b) > max(1e-12, $scale * 0.001);
    }

    /**
     * Attempts multiple naming strategies to match a DB model to a LiteLLM key.
     *
     * @param array<string, array<string, mixed>> $litellmData
     */
    private function findLiteLLMKey(Model $model, array $litellmData): ?string
    {
        $providerId = $model->getProviderId();
        $serviceLower = strtolower($model->getService());

        // 1) Direct match (e.g. "gpt-5", "claude-sonnet-4-6", "gemini-2.5-pro"),
        // but only when LiteLLM attributes the id to our own vendor — a bare id
        // is not unique across providers (see bareIdBelongsToService()).
        if (isset($litellmData[$providerId]) && $this->bareIdBelongsToService($serviceLower, $litellmData[$providerId])) {
            return $providerId;
        }

        // 2) Try all known prefixes for this service
        $prefixes = $this->pricing($serviceLower)->prefixesFor($serviceLower);
        foreach ($prefixes as $prefix) {
            $key = $prefix.'/'.$providerId;
            if (isset($litellmData[$key])) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Whether LiteLLM attributes a bare model id to the same vendor as the
     * catalog row, i.e. whether both sides price the same product.
     *
     * An entry that carries no `litellm_provider` cannot contradict the row, so
     * it is accepted: a missing attribution is not evidence of a foreign vendor.
     *
     * @param array<string, mixed> $litellmModel
     */
    private function bareIdBelongsToService(string $serviceLower, array $litellmModel): bool
    {
        $litellmProvider = $litellmModel['litellm_provider'] ?? null;

        if (!is_string($litellmProvider) || '' === $litellmProvider) {
            return true;
        }

        foreach ([...$this->pricing($serviceLower)->bareMatchVendors, ...self::PLUG_BARE_MATCH_VENDORS[$serviceLower] ?? []] as $vendor) {
            if (str_starts_with($litellmProvider, $vendor)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One `Unmatched` line, naming the foreign vendor when LiteLLM does carry
     * the bare id but attributes it elsewhere.
     *
     * "LiteLLM has never heard of this model" and "LiteLLM's only candidate
     * prices someone else's product" are different findings with the same
     * silent outcome, and this bucket is the one the procedure says to skip. A
     * first-party service whose descriptor names no vendor reads exactly like
     * the gateway case, so it says so instead of quietly dropping out of the
     * drift check.
     *
     * @param array<string, array<string, mixed>> $litellmData
     */
    private function describeUnmatched(Model $model, string $service, array $litellmData): string
    {
        $providerId = $model->getProviderId();
        $line = sprintf('%s/%s (ID %d)', $service, $providerId, $model->getId());
        $foreignVendor = $litellmData[$providerId]['litellm_provider'] ?? null;

        if (!is_string($foreignVendor) || '' === $foreignVendor) {
            return $line;
        }

        return sprintf('%s — LiteLLM carries "%s" at vendor "%s", not ours; not compared', $line, $providerId, $foreignVendor);
    }

    /**
     * Extracts pricing data from a LiteLLM model entry, handling all billing modes.
     *
     * @return array{pricing_mode: string, price_in: float, price_out: float, in_unit: string, out_unit: string, cache_price_in: float, mode_prices: array<string, float>}
     */
    private function extractPricing(array $litellmModel): array
    {
        $mode = $litellmModel['mode'] ?? 'chat';

        // TTS: billed per input character
        if ('audio_speech' === $mode && isset($litellmModel['input_cost_per_character'])) {
            $pricePerChar = (float) $litellmModel['input_cost_per_character'];

            return [
                'pricing_mode' => 'per_character',
                'price_in' => $pricePerChar,
                'price_out' => 0.0,
                'in_unit' => 'perChar',
                'out_unit' => 'perChar',
                'cache_price_in' => 0.0,
                'mode_prices' => ['input_cost_per_character' => $pricePerChar],
            ];
        }

        // Transcription: billed per second of audio
        if ('audio_transcription' === $mode && isset($litellmModel['input_cost_per_second'])) {
            $pricePerSec = (float) $litellmModel['input_cost_per_second'];

            return [
                'pricing_mode' => 'per_second',
                'price_in' => $pricePerSec,
                'price_out' => 0.0,
                'in_unit' => 'perSec',
                'out_unit' => 'perSec',
                'cache_price_in' => 0.0,
                'mode_prices' => ['input_cost_per_second' => $pricePerSec],
            ];
        }

        // Image generation with flat per-image pricing (no per-token)
        if ('image_generation' === $mode && isset($litellmModel['output_cost_per_image']) && !isset($litellmModel['input_cost_per_token'])) {
            $pricePerImage = (float) $litellmModel['output_cost_per_image'];

            return [
                'pricing_mode' => 'per_image',
                'price_in' => 0.0,
                'price_out' => $pricePerImage,
                'in_unit' => 'perImage',
                'out_unit' => 'perImage',
                'cache_price_in' => 0.0,
                'mode_prices' => ['output_cost_per_image' => $pricePerImage],
            ];
        }

        // Video generation: billed per second of output. `output_cost_per_second`
        // is the base rate; LiteLLM adds a key per resolution tier that costs more
        // than the base (`output_cost_per_second_1080p`, `_4k`) and omits the ones
        // that bill at the base rate. They are carried in mode_prices so the drift
        // check can compare our json.resolution_prices tier by tier instead of
        // only matching headline against base.
        if ('video_generation' === $mode && isset($litellmModel['output_cost_per_second'])) {
            $pricePerSec = (float) $litellmModel['output_cost_per_second'];
            $modePrices = ['output_cost_per_second' => $pricePerSec];

            foreach ($litellmModel as $key => $value) {
                if (str_starts_with((string) $key, self::RESOLUTION_TIER_PREFIX) && is_numeric($value)) {
                    $modePrices[(string) $key] = (float) $value;
                }
            }

            return [
                'pricing_mode' => 'per_second',
                'price_in' => 0.0,
                'price_out' => $pricePerSec,
                'in_unit' => 'perSec',
                'out_unit' => 'perSec',
                'cache_price_in' => 0.0,
                'mode_prices' => $modePrices,
            ];
        }

        // Rerank: a reranker returns scores, not tokens, so no provider bills an
        // output side — LiteLLM nevertheless mirrors the input rate into
        // `output_cost_per_token` on some entries (Jina), which compared against
        // the catalog's unbilled output read as drift. Cohere bills per request
        // (`input_cost_per_query`); that is the same `per_request` mode the
        // catalog authors on BID 346, so the row is compared (never auto-written)
        // instead of flagged as a structural mismatch.
        if ('rerank' === $mode) {
            $perQuery = (float) ($litellmModel['input_cost_per_query'] ?? 0.0);

            if ($perQuery > 0.0) {
                return [
                    'pricing_mode' => self::MODE_PER_REQUEST,
                    'price_in' => $perQuery,
                    'price_out' => 0.0,
                    'in_unit' => 'perRequest',
                    'out_unit' => 'perRequest',
                    'cache_price_in' => 0.0,
                    'mode_prices' => ['input_cost_per_query' => $perQuery],
                ];
            }

            return [
                'pricing_mode' => 'per_token',
                'price_in' => $this->extractPricePerMillion($litellmModel, 'input_cost_per_token'),
                'price_out' => 0.0,
                'in_unit' => 'per1M',
                'out_unit' => 'per1M',
                'cache_price_in' => 0.0,
                'mode_prices' => [],
            ];
        }

        // Default: token-based pricing (chat, embedding, token-based image gen, token-based TTS)
        $priceIn = $this->extractPricePerMillion($litellmModel, 'input_cost_per_token');
        $priceOut = $this->extractPricePerMillion($litellmModel, 'output_cost_per_token');
        $cachePrice = $this->extractPricePerMillion($litellmModel, 'cache_read_input_token_cost');

        return [
            'pricing_mode' => 'per_token',
            'price_in' => $priceIn,
            'price_out' => $priceOut,
            'in_unit' => 'per1M',
            'out_unit' => 'per1M',
            'cache_price_in' => $cachePrice,
            'mode_prices' => [],
        ];
    }

    private function extractPricePerMillion(array $litellmModel, string $key): float
    {
        $perToken = $litellmModel[$key] ?? null;
        if (null === $perToken || 0.0 === (float) $perToken) {
            return 0.0;
        }

        return (float) $perToken * 1_000_000;
    }

    private function isNullPriceRisk(Model $model, float $newPriceIn, float $newPriceOut): bool
    {
        $hasExistingPrice = $model->getPriceIn() > 0.000001 || $model->getPriceOut() > 0.000001;
        $newPriceIsZero = $newPriceIn < 0.000001 && $newPriceOut < 0.000001;

        return $hasExistingPrice && $newPriceIsZero;
    }

    /**
     * The catalog row for this model, matched the same way ModelSeeder identifies
     * it (service + provider id + tag). Null for an operator-created row that
     * is not in the catalog — those have no fingerprint for the seeder to freeze.
     *
     * @return array<string, mixed>|null
     */
    private function catalogRowFor(Model $model): ?array
    {
        $tag = $model->getTag();
        if ('' === $tag) {
            return null;
        }

        $service = strtolower($model->getService());
        $providerId = strtolower(str_replace(':', '-', $model->getProviderId()));
        $tag = strtolower($tag);
        $match = null;

        foreach (ModelCatalog::all() as $row) {
            $rowProvider = strtolower(str_replace(':', '-', (string) ($row['providerId'] ?? '')));
            if (strtolower((string) ($row['service'] ?? '')) !== $service
                || $rowProvider !== $providerId
                || strtolower((string) ($row['tag'] ?? '')) !== $tag) {
                continue;
            }

            if (null !== $match) {
                return null;
            }

            $match = $row;
        }

        return $match;
    }

    /**
     * @return array<string, mixed>
     */
    private function catalogShape(Model $model): array
    {
        return [
            'service' => $model->getService(),
            'name' => $model->getName(),
            'tag' => $model->getTag(),
            'providerId' => $model->getProviderId(),
            'priceIn' => $model->getPriceIn(),
            'inUnit' => $model->getInUnit(),
            'priceOut' => $model->getPriceOut(),
            'outUnit' => $model->getOutUnit(),
            'quality' => $model->getQuality(),
            'rating' => $model->getRating(),
            'json' => $model->getJson(),
        ];
    }

    /**
     * A previous sync wrote the price and left the fingerprint stale, so the
     * seeder froze the row. When the price already matches LiteLLM, stamp
     * ownership and refresh the fingerprint without another price write.
     * Admin-owned prices are left alone. A catalog price that moved since the
     * last stamp is also left alone — the seeder has to apply that change.
     *
     * @param array<string, mixed>|null $catalogRow
     */
    private function adoptSyncedRow(Model $model, ?array $catalogRow): void
    {
        if (null === $catalogRow) {
            return;
        }

        $shape = $this->catalogShape($model);
        if (!CatalogPriceOwnership::needsOwnershipStamp($shape, $catalogRow)) {
            return;
        }

        $currentHistory = $this->priceHistoryRepository->findCurrentPrice($model);
        if ($currentHistory && 'admin' === $currentHistory->getSource()) {
            return;
        }

        $stamped = CatalogPriceOwnership::stamp($shape, $catalogRow);
        $json = $stamped['json'] ?? null;
        if (is_array($json)) {
            $model->setJson($json);
        }
    }

    /**
     * @param array{pricing_mode: string, price_in: float, price_out: float, in_unit: string, out_unit: string, cache_price_in: float, mode_prices: array<string, float>} $pricing
     * @param array<string, mixed>|null                                                                                                                                   $catalogRow
     * @param array<string, mixed>|null                                                                                                                                   $deviation
     */
    private function updateModelPrice(Model $model, array $pricing, ?array $catalogRow, ?array $deviation): void
    {
        $pricing = CatalogPriceOwnership::keepVerifiedCacheRead($pricing, $deviation, $catalogRow, $model->getJson());
        $now = new \DateTime();

        $this->priceHistoryRepository->closeCurrentPrice($model, $now);

        $entry = new ModelPriceHistory();
        $entry->setModel($model)
            ->setPriceIn(number_format($pricing['price_in'], 8, '.', ''))
            ->setPriceOut(number_format($pricing['price_out'], 8, '.', ''))
            ->setInUnit($pricing['in_unit'])
            ->setOutUnit($pricing['out_unit'])
            ->setSource('litellm')
            ->setValidFrom($now);

        if ($pricing['cache_price_in'] > 0) {
            $entry->setCachePriceIn(number_format($pricing['cache_price_in'], 8, '.', ''));
        }

        $this->em->persist($entry);

        $model->setPriceIn($pricing['price_in']);
        $model->setPriceOut($pricing['price_out']);
        $model->setInUnit($pricing['in_unit']);
        $model->setOutUnit($pricing['out_unit']);

        $json = $model->getJson();
        $json['pricing_mode'] = $pricing['pricing_mode'];

        if ([] !== $pricing['mode_prices']) {
            $json['mode_prices'] = $pricing['mode_prices'];
        }

        if ($pricing['cache_price_in'] > 0) {
            $json['cache_read_price_per_1M'] = $pricing['cache_price_in'];
        }

        $model->setJson($json);

        // Refresh the catalog fingerprint only when the non-price fields still
        // match the catalog. An admin who renamed the model keeps a stale
        // fingerprint, so the seeder continues to preserve that edit. A pure
        // price write is stamped as LiteLLM-owned and stays eligible for the
        // next catalog update.
        if (null === $catalogRow) {
            return;
        }

        $shape = $this->catalogShape($model);
        if (!CatalogPriceOwnership::nonPriceCatalogMatches($shape, $catalogRow)) {
            return;
        }

        $stamped = CatalogPriceOwnership::stamp($shape, $catalogRow);
        $stampedJson = $stamped['json'] ?? null;
        if (is_array($stampedJson)) {
            $model->setJson($stampedJson);
        }
    }
}
