<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Entity\Model;
use App\Service\RateLimitService;
use App\Service\Usage\CachePriceResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The configuration Kilo Code and OpenCode load from Synaplan.
 *
 * Both clients share one format. After `kilo auth login <address>` they read
 * `<address>/.well-known/opencode` on every start, which sends them on to
 * `GET /v1/coding/config` with the person's key. So the model list, the
 * context windows and the prices follow the catalog without anyone editing a
 * file. The person's own `kilo.jsonc` is merged on top and wins.
 *
 * @see https://kilo.ai/docs/code-with-ai/agents/custom-models
 */
final readonly class CodingClientConfig
{
    public const PROVIDER_ID = 'synaplan';

    /** The name under which the client keeps the key it got at sign-in. */
    public const KEY_VARIABLE = 'SYNAPLAN_API_KEY';

    private const SDK = '@ai-sdk/openai-compatible';
    private const PER_MILLION = 'per1M';

    public function __construct(
        private CodingModels $models,
        private RateLimitService $rateLimits,
        private CachePriceResolver $cachePrices,
        #[Autowire('%env(APP_URL)%')]
        private string $appUrl,
    ) {
    }

    /** The address a person signs in to, without a trailing slash. */
    public function address(): string
    {
        return rtrim($this->appUrl, '/');
    }

    /** The one command that signs a terminal in and loads everything else. */
    public function loginCommand(): string
    {
        return 'kilo auth login '.$this->address();
    }

    /** The base URL of the OpenAI-compatible API. */
    public function apiBaseUrl(): string
    {
        return $this->address().'/v1';
    }

    /**
     * @return array<string, mixed> empty when no model qualifies
     */
    public function forUser(int $userId): array
    {
        $models = $this->models->forUser($userId);
        $main = $this->models->main($models, $userId);
        if (null === $main) {
            return [];
        }

        $markup = 1.0 + ($this->rateLimits->getMarkupPercent() / 100.0);
        $entries = [];
        foreach ($models as $entry) {
            $entries[$entry['id']] = $this->entry($entry['model'], $markup);
        }

        return [
            'model' => self::PROVIDER_ID.'/'.$main['id'],
            'small_model' => self::PROVIDER_ID.'/'.$this->models->small($models, $main)['id'],
            'provider' => [
                self::PROVIDER_ID => [
                    'npm' => self::SDK,
                    'name' => 'Synaplan',
                    'options' => [
                        'baseURL' => $this->apiBaseUrl(),
                        'apiKey' => '{env:'.self::KEY_VARIABLE.'}',
                    ],
                    'models' => $entries,
                ],
            ],
        ];
    }

    /**
     * `reasoning` is left out on purpose: with it the clients offer a choice
     * of effort that most providers behind this API do not take.
     *
     * @return array<string, mixed>
     */
    private function entry(Model $model, float $markup): array
    {
        $vision = $model->hasFeature('vision');
        $entry = [
            // Several services offer the same model, under one name.
            'name' => sprintf('%s (%s)', $model->getName(), $model->getService()),
            'tool_call' => true,
            'attachment' => $vision,
            'modalities' => ['input' => $vision ? ['text', 'image'] : ['text'], 'output' => ['text']],
            'limit' => CodingModelLimits::of($model)->toConfig(),
        ];
        $cost = $this->cost($model, $markup);
        if (null !== $cost) {
            $entry['cost'] = $cost;
        }

        return $entry;
    }

    /**
     * What a million tokens take from the person's budget, so the sum the
     * client shows is the sum Synaplan counts.
     *
     * @return array{input: float, output: float, cache_read: float}|null null when the model is not priced by tokens
     */
    private function cost(Model $model, float $markup): ?array
    {
        if (self::PER_MILLION !== $model->getInUnit() || self::PER_MILLION !== $model->getOutUnit()) {
            return null;
        }

        return [
            'input' => round($model->getPriceIn() * $markup, 6),
            'output' => round($model->getPriceOut() * $markup, 6),
            'cache_read' => round($this->cachePrices->effectiveCacheReadPer1M($model)['rate'] * $markup, 6),
        ];
    }
}
