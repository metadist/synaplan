<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\GroupPolicyService;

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
        private GroupPolicyService $policy,
        private OpenAiToolCallingGate $toolCallingGate,
    ) {
    }

    /**
     * @return list<array{id: string, object: string, created: int, owned_by: string, 'synaplan:kind': string, capabilities?: list<string>}>
     */
    public function forUser(int $userId): array
    {
        $candidates = [];
        foreach (array_keys(self::KINDS) as $tag) {
            foreach ($this->models->findActiveByTag($tag) as $model) {
                $candidates[] = $model;
            }
        }

        $rows = array_map(static fn (Model $model): array => [
            'id' => (int) $model->getId(),
            'service' => $model->getService(),
            'providerId' => $model->getProviderId(),
            'tag' => $model->getTag(),
        ], $candidates);
        $allowed = array_flip(array_column($this->policy->filterModelsByAllowList($userId, $rows), 'id'));

        $data = [];
        foreach ($candidates as $model) {
            $id = $model->getProviderId() ?: $model->getName();
            if ('' === $id || isset($data[$id]) || !isset($allowed[(int) $model->getId()])) {
                continue;
            }
            $data[$id] = $this->toRow($model, $id);
        }

        return array_values($data);
    }

    /**
     * @return array{id: string, object: string, created: int, owned_by: string, 'synaplan:kind': string, capabilities?: list<string>}
     */
    private function toRow(Model $model, string $id): array
    {
        $row = [
            'id' => $id,
            'object' => 'model',
            'created' => self::CREATED,
            'owned_by' => strtolower($model->getService()),
            'synaplan:kind' => self::KINDS[strtolower($model->getTag())] ?? 'chat',
        ];
        if ('chat' === $row['synaplan:kind'] && $this->toolCallingGate->allows($model)) {
            $row['capabilities'] = [OpenAiToolCallingGate::CAPABILITY];
        }

        return $row;
    }
}
