<?php

declare(strict_types=1);

namespace App\AI\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The prices `app:sync-model-prices` compares the model table with.
 *
 * LiteLLM is the main list. It does not carry every provider we sell, so two
 * providers that publish their prices without a key are read from their own
 * list: the HuggingFace router, for the partner each row is pinned to, and
 * TrustedTokens. Their entries come in LiteLLM's shape and under the key the
 * command looks a row up by (`<service>/<provider id>`), so one comparison
 * serves all three.
 *
 * The providers' own lists are for the drift check only. The command reads
 * them in a dry run and never writes a price from them.
 */
final readonly class ModelPriceReferences
{
    public const LITELLM_URL = 'https://raw.githubusercontent.com/BerriAI/litellm/main/model_prices_and_context_window.json';
    public const TRUSTEDTOKENS_URL = 'https://trustedtokens.eu/api/public/models';

    /**
     * The rate the catalog's TrustedTokens rows are converted with (ECB,
     * 2026-11-06). Whoever converts the rows at a new rate changes it here
     * too; until then every one of them reads as drift.
     */
    public const USD_PER_EUR = 1.1165;

    /** The catalog rounds a converted price to this many decimals per 1M tokens. */
    private const CONVERTED_DECIMALS = 4;

    /** The service name of the TrustedTokens rows, lowercased. */
    private const TRUSTEDTOKENS = 'trustedtokens';

    private const TIMEOUT_SECONDS = 30;
    private const TOKENS_PER_PRICE = 1_000_000;

    public function __construct(private HttpClientInterface $httpClient)
    {
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function litellm(): array
    {
        return $this->fetch(self::LITELLM_URL);
    }

    /**
     * A list that cannot be read, or that names no price, is reported by name
     * and does not stop the comparison with the others.
     *
     * @return array{entries: array<string, array<string, mixed>>, services: list<string>, notLoaded: list<string>} `services` are those whose list was read
     */
    public function providerLists(): array
    {
        $entries = [];
        $services = [];
        $notLoaded = [];

        foreach ([
            HuggingFaceRouterPins::PROVIDER => [HuggingFaceRouterPins::MODELS_URL, self::huggingFaceEntries(...)],
            self::TRUSTEDTOKENS => [self::TRUSTEDTOKENS_URL, self::trustedTokensEntries(...)],
        ] as $service => [$url, $read]) {
            try {
                $loaded = $read($this->fetch($url));
                $problem = [] === $loaded ? 'the answer names no price' : null;
            } catch (\Throwable $e) {
                $loaded = [];
                $problem = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
            }

            if (null !== $problem) {
                $notLoaded[] = sprintf('%s — %s', $url, $problem);
                continue;
            }

            $entries += $loaded;
            $services[] = $service;
        }

        return ['entries' => $entries, 'services' => $services, 'notLoaded' => $notLoaded];
    }

    /**
     * Whether the provider's own list was read and names a price for ids like
     * this one. A row this holds for that has no entry was dropped by the
     * provider. A HuggingFace id without a partner never has an entry.
     *
     * @param list<string> $services the services whose list was read, see {@see providerLists()}
     */
    public static function shouldBeListed(string $service, string $providerId, array $services): bool
    {
        $service = strtolower($service);

        return in_array($service, $services, true)
            && (HuggingFaceRouterPins::PROVIDER !== $service || HuggingFaceRouterPins::isPin($providerId));
    }

    /**
     * @return array<mixed>
     */
    private function fetch(string $url): array
    {
        return $this->httpClient->request('GET', $url, ['timeout' => self::TIMEOUT_SECONDS])->toArray();
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<string, array<string, mixed>>
     */
    private static function huggingFaceEntries(array $body): array
    {
        $entries = [];
        foreach (HuggingFaceRouterPins::prices($body) as $pin => $price) {
            $entries[HuggingFaceRouterPins::PROVIDER.'/'.$pin] = self::entry(
                HuggingFaceRouterPins::MODELS_URL,
                $price['input'],
                $price['output'],
                $price['cache_read'],
                $price['cache_write'],
            );
        }

        return $entries;
    }

    /**
     * TrustedTokens lists EUR per token without naming the currency. The
     * catalog holds USD, so the figures are converted the way its rows were.
     *
     * @param array<mixed> $body
     *
     * @return array<string, array<string, mixed>>
     */
    private static function trustedTokensEntries(array $body): array
    {
        $entries = [];
        foreach (is_array($body['models'] ?? null) ? $body['models'] : [] as $row) {
            $name = is_array($row) ? ($row['name'] ?? null) : null;
            $pricing = is_array($row) ? ($row['providers'][$row['default_provider_index'] ?? 0]['pricing'] ?? null) : null;
            if (!is_string($name) || '' === $name || !is_array($pricing)
                || !is_numeric($pricing['input'] ?? null) || !is_numeric($pricing['output'] ?? null)) {
                continue;
            }

            $entries[self::TRUSTEDTOKENS.'/'.$name] = self::entry(
                self::TRUSTEDTOKENS_URL,
                self::eurPerTokenToUsdPer1M((float) $pricing['input']),
                self::eurPerTokenToUsdPer1M((float) $pricing['output']),
                self::eurPerTokenToUsdPer1M((float) ($pricing['cache_read'] ?? 0.0)),
                0.0,
            );
        }

        return $entries;
    }

    /**
     * The inner rounding removes the noise of the per-token float, which would
     * otherwise decide a price that ends on half a unit (EUR 4.50 is USD 5.02425).
     */
    private static function eurPerTokenToUsdPer1M(float $eurPerToken): float
    {
        return round(round($eurPerToken * self::TOKENS_PER_PRICE, 6) * self::USD_PER_EUR, self::CONVERTED_DECIMALS);
    }

    /**
     * One entry in LiteLLM's shape, from USD per 1M tokens.
     *
     * @return array<string, mixed>
     */
    private static function entry(string $source, float $in, float $out, float $cacheRead, float $cacheWrite): array
    {
        return [
            'mode' => 'chat',
            'input_cost_per_token' => $in / self::TOKENS_PER_PRICE,
            'output_cost_per_token' => $out / self::TOKENS_PER_PRICE,
            'cache_read_input_token_cost' => $cacheRead / self::TOKENS_PER_PRICE,
            'cache_creation_input_token_cost' => $cacheWrite / self::TOKENS_PER_PRICE,
            'source' => $source.' (the provider\'s own list, compared only, never written)',
        ];
    }
}
