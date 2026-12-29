<?php

declare(strict_types=1);

namespace App\AI\Health\Probe;

use App\AI\Catalog\ModelListing;
use App\AI\Credential\ProviderKeyCatalog;
use App\AI\Credential\ProviderKeyStore;
use App\AI\Health\FailureKind;
use App\AI\Service\ModelListPageCursor;
use App\AI\Service\ModelProbeResult;
use App\AI\Service\ProviderModelInventoryInterface;
use App\AI\Service\ProviderModelListing;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Catalog lookup for every cloud provider whose key lives in the
 * {@see ProviderKeyStore}: Groq, OpenAI, Anthropic, Google, Mistral,
 * TrustedTokens, HuggingFace, OpenRouter and xAI.
 *
 * It reuses the endpoints {@see ProviderKeyCatalog} already declares for key
 * validation — all of them are free "list your models" calls, which is exactly
 * what outage detection needs. One class instead of one per provider: the
 * providers differ only in the JSON key their list hides behind, and eight
 * near-identical classes would drift apart the first time one of them changed.
 */
final readonly class PlatformKeyModelListProbe implements ModelListProbeInterface
{
    private const TIMEOUT_SECONDS = 12;

    /** Safety stop for paginated catalogs, so a broken cursor cannot loop forever. */
    private const MAX_PAGES = 10;

    public function __construct(
        private HttpClientInterface $httpClient,
        private ProviderKeyStore $keyStore,
        private ProviderModelInventoryInterface $inventory,
        private LoggerInterface $logger,
        private ProviderKeyCatalog $keyCatalog,
    ) {
    }

    /**
     * Only providers whose catalog endpoint really lists models, plus the ones
     * whose endpoint proves the credentials (HuggingFace's whoami-v2 and
     * OpenRouter's `/key` tell a bad key from an outage without naming a
     * model; what they serve comes from {@see servedElsewhere()}). Media and speech
     * providers (Higgsfield, TheHive, ElevenLabs) sit in the same key catalog
     * but their descriptor says `ModelListing::None` — they stay covered by
     * the passive traffic counters, as {@see ModelListProbeRegistry} documents.
     */
    public function supports(string $service): bool
    {
        $provider = mb_strtolower($service);

        return $this->keyCatalog->has($provider)
            && ModelListing::None !== $this->keyCatalog->spec($provider)->modelListing;
    }

    private function credentialsOnly(string $provider): bool
    {
        return $this->keyCatalog->has($provider)
            && ModelListing::CredentialsOnly === $this->keyCatalog->spec($provider)->modelListing;
    }

    public function probe(string $service): ProbeResult
    {
        $provider = mb_strtolower($service);
        if (!$this->supports($provider)) {
            return ProbeResult::skipped(sprintf('No catalog endpoint known for "%s".', $service));
        }

        $check = $this->keyCatalog->get($provider)['validation'];
        if (null === $check) {
            return ProbeResult::skipped(sprintf('No catalog endpoint known for "%s".', $service));
        }

        $key = $this->keyStore->getKey($provider);
        if (null === $key || '' === $key) {
            // Not an outage: this install simply never configured the provider.
            return ProbeResult::skipped('No API key configured for this provider.');
        }

        $headers = [];
        foreach ($check['headers'] as $name => $value) {
            $headers[$name] = str_replace('{key}', $key, $value);
        }

        $modelIds = [];
        $url = $check['url'];
        $pagesLeft = self::MAX_PAGES;

        // Google and Anthropic paginate; a single request silently omits models
        // that then look exactly like retirements.
        do {
            $page = $this->requestPage($check['method'], $url, $headers, $provider);
            if ($page instanceof ProbeResult) {
                return $page;
            }

            $status = $page['status'];
            $body = $page['body'];
            if (429 === $status) {
                // Rate-limiting `/models` says nothing is broken about the
                // models themselves; live traffic counters still catch real
                // inference failures.
                return ProbeResult::reachable('Provider rate-limited the catalog check (HTTP 429); skipping catalog check for this run.');
            }
            if ($status < 200 || $status >= 300) {
                return ProbeResult::failed(self::kindForStatus($status), sprintf('Provider catalog returned HTTP %d.', $status));
            }

            if ($this->credentialsOnly($provider)) {
                return $this->servedElsewhere($provider);
            }

            $modelIds = array_merge($modelIds, self::extractModelIds($body));
            $url = ModelListPageCursor::nextUrl($check['url'], $body);
        } while (null !== $url && --$pagesLeft > 0);

        $modelIds = array_values(array_unique($modelIds));

        if ([] === $modelIds) {
            // A 200 with an unparseable body means the provider is up but we
            // learned nothing. Reporting every model as retired on that basis
            // would be a catastrophic false positive.
            $this->logger->warning('Model catalog probe returned no recognisable model list', [
                'provider' => $provider,
            ]);

            return ProbeResult::reachable('Provider answered but returned no recognisable model list.');
        }

        // Never authoritative: these catalogs are partial. xAI's /v1/models
        // lists chat models only, and Google omits Imagen from models.list
        // while still serving it. Absence here is a hint, and confirm() decides.
        return ProbeResult::ok($modelIds, listingAuthoritative: false);
    }

    /**
     * Delegated to {@see ProviderModelInventoryInterface}, which the
     * availability check already uses for exactly this question. Keeping a
     * second implementation would mean two places encoding which status codes a
     * given provider returns for an unknown model — and the day one of them
     * learns that a provider answers 400 instead of 404, the other would keep
     * reporting that model as alive.
     */
    public function confirm(string $service, string $providerModelId): ModelProbeResult
    {
        if ('' === trim($providerModelId)) {
            return ModelProbeResult::Inconclusive;
        }

        return $this->inventory->probe(mb_strtolower($service), $providerModelId);
    }

    /**
     * The key endpoint proved the credentials and named no model. Where the
     * inventory reads what the provider serves from another free endpoint
     * (the HuggingFace router's public list, OpenRouter's public list),
     * that list is the hint and {@see confirm()} decides about an id it does
     * not name. The ids are matched exactly, as the availability check
     * matches them: a listed `org/model:partner` does not speak for a row
     * `model:partner`, and a listed `lab/model` not for `lab/model:nitro`,
     * which the provider is then asked about. A list that could not be read says
     * nothing about any model: the result is the bare reachability check,
     * as for a provider without such a list. The key was accepted a moment
     * ago, by {@see probe()}: the inventory is told, and does not ask again.
     */
    private function servedElsewhere(string $provider): ProbeResult
    {
        $listing = $this->inventory->fetch($provider, keyAccepted: true);
        if ($listing->isConclusive()) {
            return ProbeResult::ok($listing->modelIds, listingAuthoritative: false, exactIds: true);
        }

        return ProviderModelListing::STATUS_UNREACHABLE === $listing->status
            ? ProbeResult::reachable('Credentials accepted; the list of served models could not be read: '.($listing->detail ?? 'no answer'))
            : ProbeResult::reachable('Credentials accepted; this provider does not publish a model list.');
    }

    /**
     * One catalog page. A dropped connection, a 429, a 5xx, or a transient
     * upstream/WAF 401/403 is retried once so an edge hiccup does not count
     * against the provider without blocking web requests (`POST .../refresh`).
     *
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: array<mixed>}|ProbeResult
     */
    private function requestPage(string $method, string $url, array $headers, string $provider): array|ProbeResult
    {
        $lastError = 'the provider did not answer';
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $response = $this->httpClient->request($method, $url, [
                    'headers' => $headers,
                    'timeout' => self::TIMEOUT_SECONDS,
                ]);
                $status = $response->getStatusCode();
                if (self::shouldRetryStatus($status) && 0 === $attempt) {
                    $lastError = sprintf('HTTP %d', $status);
                    $this->logger->info('Model catalog probe retrying after an upstream error', [
                        'provider' => $provider,
                        'status' => $status,
                    ]);
                    continue;
                }

                return [
                    'status' => $status,
                    'body' => $status >= 200 && $status < 300 ? $response->toArray(false) : [],
                ];
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                if (0 === $attempt) {
                    $this->logger->info('Model catalog probe retrying after a transport error', [
                        'provider' => $provider,
                        'error' => $lastError,
                    ]);
                    continue;
                }
            }
        }

        $this->logger->info('Model catalog probe could not reach provider', [
            'provider' => $provider,
            'error' => $lastError,
        ]);

        return ProbeResult::failed(FailureKind::Transient, 'Could not reach the provider API: '.$lastError);
    }

    private static function shouldRetryStatus(int $status): bool
    {
        return 401 === $status || 403 === $status || 429 === $status || $status >= 500;
    }

    private static function kindForStatus(int $status): FailureKind
    {
        return match (true) {
            401 === $status, 403 === $status, 402 === $status => FailureKind::Credential,
            $status >= 500 => FailureKind::Transient,
            default => FailureKind::Permanent,
        };
    }

    /**
     * Pull model ids out of the two shapes these providers use: OpenAI-style
     * `{"data":[{"id":...}]}` (Groq, OpenAI, Anthropic, Mistral, xAI,
     * TrustedTokens) and Google's `{"models":[{"name":"models/..."}]}`.
     *
     * @param array<mixed> $body
     *
     * @return list<string>
     */
    private static function extractModelIds(array $body): array
    {
        $rows = [];
        foreach (['data', 'models', 'result'] as $key) {
            if (isset($body[$key]) && is_array($body[$key])) {
                $rows = $body[$key];
                break;
            }
        }

        $ids = [];
        foreach ($rows as $row) {
            if (is_string($row)) {
                $ids[] = mb_strtolower($row);
                continue;
            }
            if (!is_array($row)) {
                continue;
            }
            foreach (['id', 'name', 'model'] as $field) {
                if (isset($row[$field]) && is_string($row[$field]) && '' !== $row[$field]) {
                    $ids[] = mb_strtolower($row[$field]);
                    break;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
