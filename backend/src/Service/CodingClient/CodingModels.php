<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\AI\Credential\ChatReadinessService;
use App\Entity\Model;
use App\Service\Api\OpenAiGatewayException;
use App\Service\Api\OpenAiGatewayModels;
use App\Service\Api\OpenAiModelList;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\ModelConfigService;

/**
 * The chat models a coding client such as Kilo Code can work with, for one
 * account, and which of them it starts with.
 *
 * A coding client runs a loop: the model asks for a tool, the client runs it
 * and sends everything back. So a model qualifies only when tool calls reach
 * it, when its provider is set up here, when the account may use it, and when
 * its context window is known: a client that does not know the window never
 * condenses the conversation and runs into the provider's refusal instead.
 */
final readonly class CodingModels
{
    /**
     * The client's own instructions and tool list take about 15,000 tokens
     * (Kilo Code 7.11). A smaller window leaves no room for code.
     */
    public const MIN_CONTEXT_WINDOW = 32_000;

    private const CODE_FEATURE = 'code';

    public function __construct(
        private OpenAiModelList $modelList,
        private OpenAiGatewayModels $gatewayModels,
        private ChatReadinessService $readiness,
        private MessagesGatewayConfig $gatewayConfig,
        private ModelConfigService $modelConfig,
        private CodingModelPrices $prices,
    ) {
    }

    /**
     * Best quality first. The id is what the client sends as `model`, and the
     * model is the one a chat completion with that id runs on: several rows
     * may share an id, at another price or without tool calls.
     *
     * @return list<array{id: string, model: Model}>
     */
    public function forUser(int $userId): array
    {
        $availability = $this->readiness->providerAvailability();
        $claudeAllowed = $this->gatewayConfig->allowOperatorKey($userId);

        $shared = $this->modelList->sharedChatIds();

        $entries = [];
        foreach ($this->modelList->modelsForUser($userId) as ['id' => $id, 'model' => $model]) {
            // Asked only where the answer can differ: it takes several queries, and the list is long.
            if ($model->isRetired() || isset($shared[strtolower($id)])) {
                $model = $this->runs($id, $userId);
            }
            if (null !== $model
                && $this->modelList->passesTools($model)
                && ($model->getContextWindowTokens() ?? 0) >= self::MIN_CONTEXT_WINDOW
                && ($claudeAllowed || !self::isClaude($model))
                && $this->readiness->modelAvailability($model->getService(), $model->getProviderId(), $availability)['available']) {
                $entries[] = ['id' => $id, 'model' => $model];
            }
        }

        return $entries;
    }

    /** The model a chat completion with this id runs on. Null when it would be refused. */
    private function runs(string $id, int $userId): ?Model
    {
        try {
            return $this->gatewayModels->ofChat($id, $userId);
        } catch (OpenAiGatewayException) {
            return null;
        }
    }

    /**
     * The model a new session starts with: the installation's coding model,
     * else the person's own default chat model, else the best one that is
     * marked for code. Null when no model qualifies.
     *
     * @param list<array{id: string, model: Model}> $models from {@see forUser()}
     *
     * @return array{id: string, model: Model}|null
     */
    public function main(array $models, int $userId): ?array
    {
        $wanted = $this->gatewayConfig->codingModel();
        $defaultId = $this->modelConfig->getDefaultModel('CHAT', $userId);

        return self::first($models, static fn (array $entry): bool => $entry['id'] === $wanted)
            ?? self::first($models, static fn (array $entry): bool => $entry['model']->getId() === $defaultId)
            ?? self::first($models, static fn (array $entry): bool => $entry['model']->hasFeature(self::CODE_FEATURE))
            ?? $models[0] ?? null;
    }

    /**
     * The model for side jobs such as naming a session: the cheapest one of
     * the service the main model runs on. The clients keep it when the person
     * chooses another model, so the app and the guide name it.
     *
     * @param list<array{id: string, model: Model}> $models from {@see forUser()}
     * @param array{id: string, model: Model}       $main
     *
     * @return array{id: string, model: Model}
     */
    public function small(array $models, array $main): array
    {
        $small = $main;
        $lowest = $this->prices->perMillion($main['model'])['output'] ?? 0.0;
        foreach ($models as $entry) {
            if ($entry['model']->getService() !== $main['model']->getService()) {
                continue;
            }
            $price = $this->prices->perMillion($entry['model'])['output'] ?? 0.0;
            // A price of 0 on a service that charges means nobody entered one.
            if ($price > 0 && $price < $lowest) {
                $small = $entry;
                $lowest = $price;
            }
        }

        return $small;
    }

    /**
     * Claude runs on the installation's key only where the administrator
     * allowed that for coding clients, on this route as on `/v1/messages`.
     */
    public static function isClaude(Model $model): bool
    {
        return 'anthropic' === strtolower($model->getService())
            || str_contains(strtolower($model->getProviderId()), 'claude');
    }

    /**
     * @param list<array{id: string, model: Model}>           $models
     * @param callable(array{id: string, model: Model}): bool $matches
     *
     * @return array{id: string, model: Model}|null
     */
    private static function first(array $models, callable $matches): ?array
    {
        foreach ($models as $entry) {
            if ($matches($entry)) {
                return $entry;
            }
        }

        return null;
    }
}
