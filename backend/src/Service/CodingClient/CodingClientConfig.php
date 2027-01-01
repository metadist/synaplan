<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Entity\Model;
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

    /**
     * No model has this name, and that is the point. For side jobs such as
     * the title of a session both clients ask for `small_model`, and take the
     * model of the session when the one named does not exist (Kilo Code
     * 7.11.3 and OpenCode 1.19.6, `Provider.getSmallModel()`). So what a
     * person writes reaches the provider they chose and no other. A real
     * model here would get the side jobs of every session, and with nothing
     * here Kilo Code gives them to its own gateway when the person has an
     * account there.
     */
    private const MODEL_OF_THE_SESSION = 'model-of-the-session';

    public function __construct(
        private CodingModels $models,
        private CodingModelPrices $prices,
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

        $prices = $this->prices->ofAll(array_column($models, 'model'));
        $entries = [];
        foreach ($models as $entry) {
            $entries[$entry['id']] = self::entry($entry['model'], $prices[(int) $entry['model']->getId()] ?? null);
        }

        return [
            'model' => self::PROVIDER_ID.'/'.$main['id'],
            'small_model' => self::PROVIDER_ID.'/'.self::MODEL_OF_THE_SESSION,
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
     * @param array{input: float, output: float, cache_read: float}|null $cost
     *
     * @return array<string, mixed>
     */
    private static function entry(Model $model, ?array $cost): array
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
        if (null !== $cost) {
            $entry['cost'] = $cost;
        }

        return $entry;
    }
}
