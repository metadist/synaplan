<?php

declare(strict_types=1);

namespace App\Service\Office\Assistant;

use App\AI\Credential\ChatReadinessService;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Api\OpenAiGatewayException;
use App\Service\Api\OpenAiGatewayModels;
use App\Service\Api\OpenAiModelList;
use App\Service\ModelConfigService;

/**
 * The models the assistant in the office editor works with, as the ids the
 * gateway takes.
 *
 * The assistant reads and changes the document through tool calls, and sends
 * them with every question. A model that takes none would refuse all of them,
 * so the person's own default is passed over when it is such a model.
 */
final readonly class EditorAssistantModels
{
    public function __construct(
        private OpenAiGatewayModels $gatewayModels,
        private OpenAiModelList $modelList,
        private ModelConfigService $modelConfig,
        private ModelRepository $models,
        private ChatReadinessService $readiness,
    ) {
    }

    /** The person's default chat model, else the one of the installation, else the best that takes tools. */
    public function chat(int $userId): ?string
    {
        $availability = $this->readiness->providerAvailability();
        foreach ($this->candidates($userId) as $id) {
            if ($this->answers($id, $userId, $availability)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The person's default model for pictures. Null leaves the picture button
     * out: also when the default stands but its provider does not answer,
     * because every picture would fail then.
     */
    public function image(int $userId): ?string
    {
        try {
            $model = $this->gatewayModels->resolve('text2pic', 'TEXT2PIC', null, $userId);
        } catch (OpenAiGatewayException) {
            return null;
        }

        return $this->isUsable($model, $this->readiness->providerAvailability()) ? self::idOf($model) : null;
    }

    /** @return iterable<string> */
    private function candidates(int $userId): iterable
    {
        foreach ([$this->modelConfig->getDefaultModel('CHAT', $userId), $this->modelConfig->getDefaultModel('CHAT')] as $defaultId) {
            $default = null === $defaultId ? null : $this->models->find($defaultId);
            if ($default instanceof Model) {
                yield self::idOf($default);
            }
        }
        foreach ($this->modelList->modelsForUser($userId) as ['id' => $id, 'model' => $model]) {
            if ($this->modelList->passesTools($model)) {
                yield $id;
            }
        }
    }

    /**
     * Asked with the id, as the editor will: several models may share one, and
     * the gateway picks among them. The one it picks has to take tools, and its
     * provider has to answer. That holds for the defaults as well.
     *
     * @param array<string, bool> $availability
     */
    private function answers(string $id, int $userId, array $availability): bool
    {
        try {
            $model = $this->gatewayModels->ofChat($id, $userId);
        } catch (OpenAiGatewayException) {
            return false;
        }

        return $this->modelList->passesTools($model) && $this->isUsable($model, $availability);
    }

    /** @param array<string, bool> $availability */
    private function isUsable(Model $model, array $availability): bool
    {
        return $this->readiness->modelAvailability($model->getService(), $model->getProviderId(), $availability)['available'];
    }

    private static function idOf(Model $model): string
    {
        return $model->getProviderId() ?: $model->getName();
    }
}
