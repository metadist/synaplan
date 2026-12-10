<?php

declare(strict_types=1);

namespace App\Service\Model;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Catalog\ProviderDescriptor;
use App\AI\Catalog\ProviderKeyStoreKind;
use App\AI\Messages\Translator\OpenAiMessagesTranslator;
use App\AI\Provider\Google\Gemini4Models;
use App\AI\Provider\ReasoningLevelCatalog;
use App\Entity\Model;
use App\Model\ModelCatalog;

/**
 * What a person needs to know to choose a model in Synaplan Desktop: where it
 * runs, what it costs, how good it is, and which effort levels can be set.
 *
 * Every fact is optional. A fact the row does not have is left out of the
 * result, so a client can tell "not published" from a value.
 */
final class DesktopModelFacts
{
    /** {@see ProviderBranding::$flag} prefix of a jurisdiction badge. */
    private const FLAG_PREFIX = 'circle-flags:';

    /** The flag of a provider whose jurisdiction is not known. */
    private const FLAG_UNKNOWN = 'un';

    /** `meta.jurisdiction` of a model on the operator's own machines. */
    private const JURISDICTION_LOCAL = 'local';

    /**
     * @return array{
     *     description?: string,
     *     quality?: float,
     *     priceKnown: bool,
     *     priceIn?: float,
     *     priceOut?: float,
     *     priceInUnit?: string,
     *     priceOutUnit?: string,
     *     country?: string,
     *     local?: true,
     *     features?: list<string>,
     *     contextWindow?: int,
     *     effortLevels?: list<string>,
     *     effortDefault?: string
     * }
     */
    public static function of(Model $model): array
    {
        $facts = ['priceKnown' => $model->isPriceKnown()];

        $description = self::description($model);
        if (null !== $description) {
            $facts['description'] = $description;
        }

        if ($model->getQuality() > 0.0) {
            $facts['quality'] = $model->getQuality();
        }

        if ($facts['priceKnown']) {
            $facts['priceIn'] = $model->getPriceIn();
            $facts['priceOut'] = $model->getPriceOut();
            $facts['priceInUnit'] = $model->getInUnit();
            $facts['priceOutUnit'] = $model->getOutUnit();
        }

        $facts += self::place($model);

        $features = self::features($model);
        if ([] !== $features) {
            $facts['features'] = $features;
        }

        $contextWindow = $model->getContextWindowTokens();
        if (null !== $contextWindow) {
            $facts['contextWindow'] = $contextWindow;
        }

        $levels = self::effortLevels($model);
        if (null !== $levels && [] !== $levels) {
            $facts['effortLevels'] = $levels;
            $default = self::effortDefault($model, $levels);
            if (null !== $default) {
                $facts['effortDefault'] = $default;
            }
        }

        return $facts;
    }

    /**
     * The effort levels a client can set in the body of POST /v1/messages
     * (`output_config.effort`) for this model, cheapest first.
     *
     * A level is listed only where the gateway hands it to the provider:
     * Anthropic receives the body as sent, OpenAI reasoning models are mapped
     * on the Responses route, and Gemini models with a thinking level are
     * mapped too. Every other route drops the field, so its models list none.
     *
     * @return list<string>|null
     */
    public static function effortLevels(Model $model): ?array
    {
        $providerId = $model->getProviderId();
        $levels = ReasoningLevelCatalog::levels($model->getService(), $providerId, self::features($model));
        if (null === $levels) {
            return null;
        }

        return match (ModelCatalog::normalizeProvider($model->getService())) {
            'anthropic' => $levels,
            'openai' => OpenAiMessagesTranslator::usesCompletionTokens($providerId) ? $levels : null,
            'google' => Gemini4Models::usesThinkingLevel($providerId) ? $levels : null,
            default => null,
        };
    }

    /**
     * The level a request without `output_config.effort` runs at, where the
     * gateway chooses it: on the OpenAI Responses route that is the cheapest
     * tier of the model's family, whatever default the catalog row names for
     * the chat. Anthropic and Gemini get no level from the gateway and decide
     * themselves, so there is none to name for them.
     *
     * @param list<string> $levels
     */
    private static function effortDefault(Model $model, array $levels): ?string
    {
        if ('openai' !== ModelCatalog::normalizeProvider($model->getService())) {
            return null;
        }

        $lowest = OpenAiMessagesTranslator::lowestResponsesEffort($model->getProviderId());

        return null !== $lowest && \in_array($lowest, $levels, true) ? $lowest : null;
    }

    /**
     * The row's own description, or the one the catalog seeds into its JSON:
     * a seeded row has no description column.
     */
    private static function description(Model $model): ?string
    {
        $description = trim((string) $model->getDescription());
        if ('' !== $description) {
            return $description;
        }

        $seeded = $model->getJson()['description'] ?? null;
        if (!\is_string($seeded) || '' === trim($seeded)) {
            return null;
        }

        return trim($seeded);
    }

    /**
     * Where the model processes data. The row's own `meta.jurisdiction` wins
     * over the provider's flag, because one provider can host in several
     * places.
     *
     * @return array{country?: string, local?: true}
     */
    private static function place(Model $model): array
    {
        $descriptor = ProviderCatalog::builtIn()->find(ModelCatalog::normalizeProvider($model->getService()));
        $branding = $descriptor?->branding;
        $place = [];
        if (null !== $descriptor && self::runsOnTheOperatorsMachines($descriptor)) {
            $place['local'] = true;
        }

        $meta = $model->getJson()['meta'] ?? null;
        $jurisdiction = \is_array($meta) ? ($meta['jurisdiction'] ?? null) : null;
        if (\is_string($jurisdiction) && '' !== trim($jurisdiction)) {
            $jurisdiction = trim($jurisdiction);
            if (self::JURISDICTION_LOCAL === strtolower($jurisdiction)) {
                $place['local'] = true;

                return $place;
            }
            $country = self::countryCode($jurisdiction);
            if (null !== $country) {
                $place['country'] = $country;
            }

            return $place;
        }

        if (null !== $branding && str_starts_with($branding->flag, self::FLAG_PREFIX)) {
            $code = substr($branding->flag, \strlen(self::FLAG_PREFIX));
            if (self::FLAG_UNKNOWN !== strtolower($code)) {
                $country = self::countryCode($code);
                if (null !== $country) {
                    $place['country'] = $country;
                }
            }
        }

        return $place;
    }

    /**
     * A provider drawn as local runs on the operator's own machines, with one
     * exception: an endpoint of the registry is any host an administrator
     * entered, a public one included. Such a model is local only when its
     * row says so (`meta.jurisdiction`).
     */
    private static function runsOnTheOperatorsMachines(ProviderDescriptor $descriptor): bool
    {
        return $descriptor->branding->local && ProviderKeyStoreKind::EndpointRegistry !== $descriptor->key?->store;
    }

    /**
     * An ISO 3166-1 alpha-2 code in upper case (or `EU`); null for anything else.
     */
    private static function countryCode(string $raw): ?string
    {
        $code = strtoupper(trim($raw));

        return 1 === preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
    }

    /**
     * @return list<string>
     */
    private static function features(Model $model): array
    {
        $features = [];
        foreach ($model->getFeatures() as $feature) {
            if (\is_string($feature) && '' !== $feature && !\in_array($feature, $features, true)) {
                $features[] = $feature;
            }
        }

        return $features;
    }
}
