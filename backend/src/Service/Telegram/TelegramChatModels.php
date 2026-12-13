<?php

declare(strict_types=1);

namespace App\Service\Telegram;

use App\Repository\ModelRepository;
use App\Service\Iam\Policy\GroupPolicyService;

/**
 * The chat models a Telegram chat offers under an answer, to have it
 * answered again by another model.
 *
 * The list holds the active chat models the account of the bot may use,
 * in the order of the catalog, and no more than fit under a message. It
 * is filtered the way the model picker of the app is, so a button never
 * names a model the turn would pass over.
 */
final readonly class TelegramChatModels
{
    private const CAPABILITY = 'CHAT';

    /** How many buttons fit under a message. */
    private const MAX_MODELS = 8;

    public function __construct(
        private ModelRepository $models,
        private GroupPolicyService $policy,
    ) {
    }

    /**
     * The buttons of one account: every active chat row is asked about,
     * and the first that pass are offered, up to {@see MAX_MODELS}.
     *
     * @return array<int, string> the id of each row → the name on its button
     */
    public function forAccount(?int $userId): array
    {
        $rows = [];
        foreach ($this->models->findByTag('chat', true) as $model) {
            if (1 !== $model->getActive() || null === $model->getId()) {
                continue;
            }
            $rows[] = [
                'id' => $model->getId(),
                'service' => $model->getService(),
                'providerId' => $model->getProviderId(),
                'tag' => $model->getTag(),
                'name' => $model->getName(),
            ];
        }

        $offered = [];
        foreach ($this->policy->filterModelsByAllowList($userId, $rows, self::CAPABILITY) as $row) {
            $offered[(int) $row['id']] = (string) $row['name'];
            if (count($offered) >= self::MAX_MODELS) {
                break;
            }
        }

        return $offered;
    }
}
