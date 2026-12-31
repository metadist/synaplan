<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotAllowedException;
use App\Service\Iam\Policy\ModelNotInPlanException;
use App\Service\ModelConfigService;

/**
 * Resolves the `model` of an OpenAI-compatible request for one capability:
 * chat completions, embeddings and images. A named model must be an active
 * row with that tag (BPROVID is not unique across tags) that the seat of
 * the account and the group allow-list accept; an omitted model is the
 * caller's default. The chat model a published assistant brings along is
 * asked about as well: the seat of the caller has to reach it
 * ({@see ofAssistant()}).
 */
final readonly class OpenAiGatewayModels
{
    public function __construct(
        private ModelRepository $models,
        private ModelConfigService $modelConfig,
        private ModelAllowListGuard $allowList,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function modelField(array $body): ?string
    {
        $model = $body['model'] ?? null;
        if (null !== $model && !\is_string($model)) {
            throw OpenAiGatewayException::invalid('model must be a string', 'invalid_model');
        }

        return null === $model || '' === trim($model) ? null : trim($model);
    }

    /**
     * A named model must be active, carry `$tag` and pass the seat rule and
     * the group allow-list; there is no fallback to the default for a name
     * that does not resolve. A configured default of one of
     * `$identityCapabilities` wins on identity, because BPROVID is not
     * unique across rows, and is never refused by the allow-list. The
     * configured default is one the seat reaches.
     *
     * @param string       $tag                  BMODELS.BTAG, e.g. `vectorize`
     * @param string       $capability           DEFAULTMODEL capability, e.g. `VECTORIZE`
     * @param list<string> $identityCapabilities defaults that win on identity; empty means `[$capability]`
     *
     * @throws OpenAiGatewayException 404 `model_not_found`, 403 `model_not_in_plan` or `model_not_allowed`
     */
    public function resolve(string $tag, string $capability, ?string $requested, int $userId, array $identityCapabilities = []): Model
    {
        $configured = null;
        if (null !== $requested) {
            $configured = $this->configuredDefault($tag, $requested, $userId, [] === $identityCapabilities ? [$capability] : $identityCapabilities);
            $model = $configured ?? $this->models->findActiveByTagAndIdentity($tag, $requested);
        } else {
            $defaultId = $this->modelConfig->getDefaultModel($capability, $userId);
            $model = null !== $defaultId ? $this->models->find($defaultId) : null;
        }

        if ($model instanceof Model && $model->isRetired()) {
            $replacementId = $this->modelConfig->replacementForRetiredModel((int) $model->getId(), $capability, $userId);
            $model = null !== $replacementId ? $this->models->find($replacementId) : null;
        }

        if (!$model instanceof Model || 1 !== $model->getActive() || !self::hasTag($model, $tag)) {
            throw OpenAiGatewayException::modelNotFound($requested, $tag);
        }

        // The caller's configured default already passed the seat rule and the
        // allow-list, or an admin locked it; naming it must not answer 403.
        if (null !== $requested && $model !== $configured) {
            try {
                $this->allowList->assertAllowed($userId, $model, $requested);
            } catch (ModelNotAllowedException $e) {
                throw OpenAiGatewayException::modelNotAllowed($e);
            }
        }

        return $model;
    }

    /**
     * The model a chat completion runs on. The default chat model and the
     * default for sorting both win on identity.
     *
     * @throws OpenAiGatewayException as {@see resolve()}
     */
    public function ofChat(?string $requested, int $userId): Model
    {
        return $this->resolve('chat', 'CHAT', $requested, $userId, ['CHAT', 'SORT']);
    }

    /**
     * The chat model of a published assistant, for the caller who names
     * the assistant as the `model`. The assistant picked the model, the
     * caller runs it, so the seat of the caller has to reach it.
     *
     * @param string $alias the `assistant:<slug>` the caller sent, quoted back in the error
     *
     * @throws OpenAiGatewayException 403 `model_not_in_plan`
     */
    public function ofAssistant(Model $model, string $alias, int $userId): Model
    {
        try {
            $this->allowList->assertInPlan($userId, $model, $alias, 'CHAT');
        } catch (ModelNotInPlanException $e) {
            throw OpenAiGatewayException::modelNotAllowed($e);
        }

        return $model;
    }

    /**
     * @param list<string> $capabilities
     */
    private function configuredDefault(string $tag, string $requested, int $userId, array $capabilities): ?Model
    {
        foreach ($capabilities as $capability) {
            $configuredId = $this->modelConfig->getConfiguredDefaultModel($capability, $userId);
            $configured = null !== $configuredId ? $this->models->find($configuredId) : null;
            if ($configured instanceof Model && 1 === $configured->getActive() && self::hasTag($configured, $tag)
                && ($configured->getProviderId() === $requested || $configured->getName() === $requested)) {
                return $configured;
            }
        }

        return null;
    }

    private static function hasTag(Model $model, string $tag): bool
    {
        return strtolower($model->getTag()) === strtolower($tag);
    }
}
