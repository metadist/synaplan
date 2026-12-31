<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\ModelAllowListGuard;

/**
 * The rows of `GET /v1/models`: every active model an API route can run,
 * filtered by the caller's group allow-list, one row per id.
 *
 * `synaplan:kind` says which route takes the model. The allow-list runs
 * first; when two allowed rows then share an id (a chat model and its
 * vision twin, say), the kind listed first in {@see KINDS} wins, so the id
 * stays unique as OpenAI clients expect.
 */
final readonly class OpenAiModelList
{
    /** BMODELS.BTAG => synaplan:kind, in the order that wins on a shared id. */
    public const KINDS = [
        'chat' => 'chat',
        'vectorize' => 'embedding',
        'text2pic' => 'image',
        'text2vid' => 'video',
        'text2sound' => 'speech',
        'sound2text' => 'transcription',
    ];

    /** The catalog has no release date per row; OpenAI clients only need an integer. */
    private const CREATED = 1700000000;

    public function __construct(
        private ModelRepository $models,
        private ModelAllowListGuard $allowList,
        private OpenAiToolCallingGate $toolCallingGate,
    ) {
    }

    /**
     * @return list<array{id: string, object: string, created: int, owned_by: string, name: string, 'synaplan:kind': string, context_window?: int, max_completion_tokens?: int, capabilities?: list<string>}>
     */
    public function forUser(int $userId): array
    {
        return array_map(
            fn (array $entry): array => $this->toRow($entry['model'], $entry['id']),
            $this->modelsForUser($userId),
        );
    }

    /**
     * The model behind each row of {@see forUser()}, in the same order, with
     * the id a client sends as `model`.
     *
     * @return list<array{id: string, model: Model}>
     */
    public function modelsForUser(int $userId): array
    {
        $candidates = [];
        foreach (array_keys(self::KINDS) as $tag) {
            foreach ($this->models->findActiveByTag($tag) as $model) {
                $candidates[] = $model;
            }
        }

        $entries = [];
        $seen = [];
        foreach ($this->allowList->filterAllowed($userId, $candidates) as $model) {
            $id = $model->getProviderId() ?: $model->getName();
            if ('' === $id || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $entries[] = ['id' => $id, 'model' => $model];
        }

        return $entries;
    }

    /** The `synaplan:kind` of a model: which route takes it. */
    public static function kindOf(Model $model): string
    {
        return self::KINDS[strtolower($model->getTag())] ?? 'chat';
    }

    /** Whether `/v1/chat/completions` passes tool calls through to this model. */
    public function passesTools(Model $model): bool
    {
        return 'chat' === self::kindOf($model) && $this->toolCallingGate->allows($model);
    }

    /**
     * A chat model says how much text it takes and writes, where the catalog
     * knows it: a client that keeps a long conversation condenses it by that.
     *
     * @return array{id: string, object: string, created: int, owned_by: string, name: string, 'synaplan:kind': string, context_window?: int, max_completion_tokens?: int, capabilities?: list<string>}
     */
    private function toRow(Model $model, string $id): array
    {
        $row = [
            'id' => $id,
            'object' => 'model',
            'created' => self::CREATED,
            'owned_by' => strtolower($model->getService()),
            'name' => $model->getName(),
            'synaplan:kind' => self::kindOf($model),
        ];
        if ('chat' === $row['synaplan:kind']) {
            $row += array_filter([
                'context_window' => $model->getContextWindowTokens(),
                'max_completion_tokens' => $model->getMaxOutputTokens(),
            ]);
        }
        if ($this->passesTools($model)) {
            $row['capabilities'] = [OpenAiToolCallingGate::CAPABILITY];
        }

        return $row;
    }
}
