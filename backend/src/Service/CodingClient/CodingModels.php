<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\AI\Credential\ChatReadinessService;
use App\Entity\Model;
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
        private ChatReadinessService $readiness,
        private MessagesGatewayConfig $gatewayConfig,
        private ModelConfigService $modelConfig,
    ) {
    }

    /**
     * Best quality first. The id is what the client sends as `model`. The
     * list of the API holds only models the plan and the group of the account
     * allow.
     *
     * @return list<array{id: string, model: Model}>
     */
    public function forUser(int $userId): array
    {
        $availability = $this->readiness->providerAvailability();
        $claudeAllowed = $this->gatewayConfig->allowOperatorKey($userId);

        return array_values(array_filter(
            $this->modelList->modelsForUser($userId),
            fn (array $entry): bool => $this->modelList->passesTools($entry['model'])
                && ($entry['model']->getContextWindowTokens() ?? 0) >= self::MIN_CONTEXT_WINDOW
                && ($claudeAllowed || !self::isClaude($entry['model']))
                && $this->readiness->modelAvailability($entry['model']->getService(), $entry['model']->getProviderId(), $availability)['available'],
        ));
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
     * the same service, so no part of the conversation reaches another
     * provider than the one that writes the code.
     *
     * @param list<array{id: string, model: Model}> $models from {@see forUser()}
     * @param array{id: string, model: Model}       $main
     *
     * @return array{id: string, model: Model}
     */
    public function small(array $models, array $main): array
    {
        $small = $main;
        foreach ($models as $entry) {
            $price = $entry['model']->getPriceOut();
            // A price of 0 on a service that charges means nobody entered one.
            if ($entry['model']->getService() === $main['model']->getService()
                && $price > 0 && $price < $small['model']->getPriceOut()) {
                $small = $entry;
            }
        }

        return $small;
    }

    /**
     * Claude runs on the installation's key only where the administrator
     * allowed that for coding clients, on this route as on `/v1/messages`.
     */
    private static function isClaude(Model $model): bool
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
