<?php

declare(strict_types=1);

namespace App\AI\Service;

/**
 * What the HuggingFace router says about the model ids we send to it.
 *
 * A HuggingFace row holds a pin, `<model>:<partner>`: the model and the
 * inference partner that serves it. The token check (`whoami-v2`) knows
 * nothing about either. The router does, and for free and without a key:
 *
 *   - `GET /v1/models` lists every chat model with its partners. One read
 *     settles every pin that is live.
 *   - `GET /v1/models/<model>` answers for one model. It is asked only about
 *     an id the list did not name, and it is what makes "not in the list"
 *     into "the router does not serve this".
 *
 * A partner counts when its `status` is `live`, with or without a price. The
 * model library leaves out a host without a price because nobody can pick
 * it; a pin that points at it still answers.
 *
 * This class holds the rules and reads no network. {@see ProviderModelInventory}
 * makes the two requests.
 */
final class HuggingFaceRouterPins
{
    public const PROVIDER = 'huggingface';
    public const MODELS_URL = 'https://router.huggingface.co/v1/models';

    private const LIVE = 'live';

    /**
     * Suffixes that tell the router how to choose a partner. They name no
     * partner, so the id is served as long as any partner is live.
     */
    private const ROUTING_POLICIES = ['fastest', 'cheapest', 'preferred'];

    /** One path segment of a model id: `moonshotai`, `Kimi-K2.6`. */
    private const SEGMENT = '[A-Za-z0-9][A-Za-z0-9._-]*';

    /**
     * Every id the list serves, lowercased: `<model>:<partner>` for each live
     * partner, and `<model>` and its routing policies while one is live.
     *
     * @param array<mixed> $body the decoded answer of {@see MODELS_URL}
     *
     * @return list<string> empty when the body is no model list or names no live partner
     */
    public static function served(array $body): array
    {
        $rows = $body['data'] ?? null;
        if (!is_array($rows)) {
            return [];
        }

        $ids = [];
        foreach ($rows as $row) {
            $model = is_array($row) ? ($row['id'] ?? null) : null;
            if (!is_string($model) || '' === trim($model)) {
                continue;
            }

            $model = mb_strtolower(trim($model));
            $partners = self::livePartners($row);
            if ([] === $partners) {
                continue;
            }

            $ids[] = $model;
            foreach ([...$partners, ...self::ROUTING_POLICIES] as $suffix) {
                $ids[] = $model.':'.$suffix;
            }
        }

        return array_values(array_unique($ids));
    }

    /** Whether the id names one partner, and not only a model or a routing policy. */
    public static function isPin(string $providerModelId): bool
    {
        $suffix = self::split($providerModelId)['suffix'];

        return null !== $suffix && !in_array($suffix, self::ROUTING_POLICIES, true);
    }

    /**
     * What each live partner charges for each model, by pin, in USD per 1M
     * tokens as the router prints it. A rate the router does not print is 0.
     *
     * Only a pin has a price: without a partner, or with a routing policy, the
     * router picks the host per request. A partner without a price is left out.
     * The model keeps its case, as a catalog row writes it.
     *
     * @param array<mixed> $body the decoded answer of {@see MODELS_URL}
     *
     * @return array<string, array{input: float, output: float, cache_read: float, cache_write: float}>
     */
    public static function prices(array $body): array
    {
        $prices = [];
        foreach (is_array($body['data'] ?? null) ? $body['data'] : [] as $row) {
            $model = is_array($row) ? ($row['id'] ?? null) : null;
            if (!is_string($model) || '' === trim($model)) {
                continue;
            }

            foreach (self::liveProviders($row) as $partner => $provider) {
                $pricing = $provider['pricing'] ?? null;
                if (!is_array($pricing) || !is_numeric($pricing['input'] ?? null) || !is_numeric($pricing['output'] ?? null)) {
                    continue;
                }

                $prices[trim($model).':'.$partner] = [
                    'input' => (float) $pricing['input'],
                    'output' => (float) $pricing['output'],
                    'cache_read' => (float) ($pricing['input_cache_read'] ?? 0.0),
                    'cache_write' => (float) ($pricing['input_cache_write'] ?? 0.0),
                ];
            }
        }

        return $prices;
    }

    /**
     * Where the router answers for the model of this id, or null when the id
     * is not one a request can be built from.
     */
    public static function modelUrl(string $providerModelId): ?string
    {
        $model = self::split($providerModelId)['model'];
        if (1 !== preg_match('#^'.self::SEGMENT.'(?:/'.self::SEGMENT.')?$#', $model)) {
            return null;
        }

        return self::MODELS_URL.'/'.implode('/', array_map(rawurlencode(...), explode('/', $model)));
    }

    /**
     * The verdict for one id from the router's answer about its model.
     *
     * Gone needs the router's own word: it names the model's partners and
     * this one is not live among them, or it does not know the model of a
     * pin at all. Every other answer leaves the question open.
     *
     * @param array<mixed> $body the decoded answer of {@see modelUrl()}, empty unless the status is 2xx
     */
    public static function verdict(string $providerModelId, int $status, array $body): ModelProbeResult
    {
        $suffix = self::split($providerModelId)['suffix'];

        if (404 === $status) {
            // The router knows chat models only. An id without a suffix may
            // be an embedding or image model that another route serves; an id
            // with one is sent to chat completions and nowhere else.
            return null === $suffix ? ModelProbeResult::Inconclusive : ModelProbeResult::Gone;
        }

        $row = $body['data'] ?? null;
        if ($status < 200 || $status >= 300 || !is_array($row) || !is_array($row['providers'] ?? null)) {
            return ModelProbeResult::Inconclusive;
        }

        $partners = self::livePartners($row);
        $served = null === $suffix || in_array($suffix, self::ROUTING_POLICIES, true)
            ? [] !== $partners
            : in_array($suffix, $partners, true);

        return $served ? ModelProbeResult::Alive : ModelProbeResult::Gone;
    }

    /**
     * `moonshotai/Kimi-K2.6:deepinfra` is the model `moonshotai/Kimi-K2.6`
     * and the suffix `deepinfra`. The suffix is lowercased, the model is not:
     * the router's single-model address is case-sensitive.
     *
     * @return array{model: string, suffix: string|null}
     */
    private static function split(string $providerModelId): array
    {
        $id = trim($providerModelId);
        $colon = strrpos($id, ':');
        if (false === $colon) {
            return ['model' => $id, 'suffix' => null];
        }

        $suffix = mb_strtolower(substr($id, $colon + 1));

        // An id that ends in a colon names neither a partner nor a policy.
        // Its model part is emptied so that no request is built from it.
        return '' === $suffix
            ? ['model' => '', 'suffix' => null]
            : ['model' => substr($id, 0, $colon), 'suffix' => $suffix];
    }

    /**
     * @param array<mixed> $row one model of the router
     *
     * @return list<string> lowercased partner slugs whose status is live
     */
    private static function livePartners(array $row): array
    {
        $partners = [];
        foreach (self::liveProviders($row) as $partner => $provider) {
            $partners[] = $partner;
        }

        return array_values(array_unique($partners));
    }

    /**
     * @param array<mixed> $row one model of the router
     *
     * @return iterable<string, array<mixed>> the live entries of `providers`, by lowercased partner slug
     */
    private static function liveProviders(array $row): iterable
    {
        foreach (is_array($row['providers'] ?? null) ? $row['providers'] : [] as $provider) {
            $slug = is_array($provider) ? ($provider['provider'] ?? null) : null;
            if (is_string($slug) && '' !== trim($slug) && self::LIVE === ($provider['status'] ?? null)) {
                yield mb_strtolower(trim($slug)) => $provider;
            }
        }
    }
}
