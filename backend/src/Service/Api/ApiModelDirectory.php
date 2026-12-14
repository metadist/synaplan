<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Entity\User;
use App\Service\Agent\AssistantAliasResolver;

/**
 * The ids a person can send as `model` with an API key, for the API page.
 *
 * The models are the rows of `GET /v1/models`, in the same order, with the
 * facts a client's "add model" form asks for. The assistants are the
 * `assistant:<slug>` aliases that list adds after them.
 */
final readonly class ApiModelDirectory
{
    public function __construct(
        private OpenAiModelList $modelList,
        private AssistantAliasResolver $assistants,
    ) {
    }

    /**
     * @return array{
     *     models: list<array{id: string, kind: string, name: string, provider: string, contextWindow: int|null, reasoning: bool, vision: bool, tools: bool}>,
     *     assistants: list<array{id: string, name: string}>
     * }
     */
    public function forUser(User $user): array
    {
        $models = [];
        foreach ($this->modelList->modelsForUser((int) $user->getId()) as ['id' => $id, 'model' => $model]) {
            $kind = OpenAiModelList::kindOf($model);
            $chat = 'chat' === $kind;
            $models[] = [
                'id' => $id,
                'kind' => $kind,
                'name' => $model->getName(),
                'provider' => $model->getService(),
                'contextWindow' => $model->getContextWindowTokens(),
                'reasoning' => $chat && $model->hasFeature('reasoning'),
                'vision' => $chat && $model->hasFeature('vision'),
                'tools' => $this->modelList->passesTools($model),
            ];
        }

        $assistants = array_map(
            static fn (array $assistant): array => [
                'id' => AssistantAliasResolver::PREFIX.$assistant['slug'],
                'name' => $assistant['name'],
            ],
            $this->assistants->listAssistants($user, [AssistantAliasResolver::EVENT_API], true),
        );

        return ['models' => $models, 'assistants' => $assistants];
    }
}
