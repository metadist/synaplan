<?php

declare(strict_types=1);

namespace App\Service\Model;

use App\AI\Catalog\ProviderCatalog;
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

        $description = trim((string) $model->getDescription());
        if ('' !== $description) {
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
            $facts['effortDefault'] = ReasoningLevelCatalog::defaultLevel($levels, $model->getJson());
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
     * Where the model processes data. The row's own `meta.jurisdiction` wins
     * over the provider's flag, because one provider can host in several
     * places.
     *
     * @return array{country?: string, local?: true}
     */
    private static function place(Model $model): array
    {
        $branding = ProviderCatalog::builtIn()->find(ModelCatalog::normalizeProvider($model->getService()))?->branding;
        $place = [];
        if (true === $branding?->local) {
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
