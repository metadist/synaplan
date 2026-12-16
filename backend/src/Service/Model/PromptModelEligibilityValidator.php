<?php

declare(strict_types=1);

namespace App\Service\Model;

use App\Entity\User;
use App\Repository\ModelRepository;
use App\Service\Embedding\EmbeddingModelChangeGuard;
use App\Service\Embedding\Exception\PremiumRequiredException;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotInPlanException;
use App\Service\Model\Exception\InvalidPromptModelException;

/**
 * Validates that a user is allowed to pin a specific model as the
 * `aiModel` metadata on a task prompt.
 *
 * Background — issue #891
 * -----------------------
 * `/api/v1/config/models/defaults` blocks non-premium users from
 * switching the VECTORIZE model via {@see EmbeddingModelChangeGuard}.
 * Before this validator the `PromptController` (and the legacy API)
 * accepted any model id into the prompt's `aiModel` metadata field,
 * letting a free user assign a VECTORIZE-tagged model to a prompt and
 * therefore bypass the config-page premium gate.
 *
 * This service is the single point of truth for "may this user pin
 * model X as a prompt's aiModel?". It deliberately reuses the existing
 * embedding guard rather than inventing a new "premium model" flag —
 * the codebase has no per-model premium attribute today (see the
 * orgaralf comment on issue #891). When such an attribute is later
 * introduced, the extra check belongs here and nowhere else.
 *
 * The validator is intentionally minimal:
 *   - `null`, `0`, `-1` and any value <= 0 mean "no override" and are
 *     a no-op (the existing UI uses `-1` as the "use default" sentinel,
 *     see `PromptService::loadMetadataForPrompt`).
 *   - Unknown / inactive models are rejected with
 *     {@see InvalidPromptModelException} (HTTP 400 at the controller
 *     boundary) — saving a stale id is a frontend bug and never useful.
 *   - VECTORIZE/EMBEDDING-tagged models go through
 *     {@see EmbeddingModelChangeGuard::assertCanChange()} so the same
 *     subscription tier rule applies on both surfaces. Premium and
 *     admin users keep working as before.
 *   - A chat or vision model outside the plan of the account's seat is
 *     refused with {@see ModelNotInPlanException} (HTTP 403), as a
 *     default the person saves is. A model of another kind is reached
 *     for what it is: what the prompt is used for decides that, when it
 *     is used.
 */
final readonly class PromptModelEligibilityValidator
{
    /** Tags that identify embedding-only models — kept in sync with {@see PickerCapabilities::forTag()}. */
    private const EMBEDDING_TAGS = ['VECTORIZE', 'EMBEDDING'];

    /** The `aiModel` value for "no pinned model", as PromptService reads it back. */
    public const NO_MODEL_OVERRIDE = -1;

    public function __construct(
        private ModelRepository $modelRepository,
        private EmbeddingModelChangeGuard $embeddingChangeGuard,
        private ?ModelAllowListGuard $plan = null,
    ) {
    }

    /**
     * Swap a retired `aiModel` for the model that replaced it.
     *
     * The frontend sends the whole metadata map on every save, so a pin
     * stored before its model was retired comes back with an unrelated edit
     * (for example the MCP opt-in) and would fail {@see assertMetadataAllowed()}.
     * Chat already routes a retired pin to its successor; this stores what
     * chat uses. With no live successor the pin becomes "use the default",
     * which is also what chat does. A model an operator switched off without
     * retiring it is left alone and still rejected.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    public function withRetiredModelReplaced(array $metadata): array
    {
        $rawModelId = $metadata['aiModel'] ?? null;
        if (!is_numeric($rawModelId) || (int) $rawModelId <= 0) {
            return $metadata;
        }

        $model = $this->modelRepository->find((int) $rawModelId);
        if (null === $model || null === $model->getRetiredOn()) {
            return $metadata;
        }

        $metadata['aiModel'] = $this->modelRepository->findLiveSuccessorId((int) $rawModelId) ?? self::NO_MODEL_OVERRIDE;

        return $metadata;
    }

    /**
     * Validate every model-bearing field in the given prompt metadata.
     *
     * Currently only the `aiModel` key is gated; new fields can be
     * added here in the future without touching the call sites.
     *
     * @param array<string, mixed> $metadata raw metadata payload as provided by the client
     *
     * @throws InvalidPromptModelException when a referenced model id is unknown or inactive
     * @throws PremiumRequiredException    when the user's plan does not allow the chosen model
     * @throws ModelNotInPlanException     when the seat of the user does not reach the chosen model
     */
    public function assertMetadataAllowed(User $user, array $metadata): void
    {
        if (!array_key_exists('aiModel', $metadata)) {
            return;
        }

        $rawModelId = $metadata['aiModel'];
        if (!is_numeric($rawModelId)) {
            // Non-numeric values are coerced to 0 by PromptService and
            // therefore silently disable the override. Skip — nothing
            // to validate.
            return;
        }

        $modelId = (int) $rawModelId;
        if ($modelId <= 0) {
            return;
        }

        $model = $this->modelRepository->find($modelId);
        if (!$model || 1 !== $model->getActive()) {
            throw new InvalidPromptModelException($modelId);
        }

        if (in_array(strtoupper($model->getTag()), self::EMBEDDING_TAGS, true)) {
            $this->embeddingChangeGuard->assertCanChange($user);
        }

        // The seat rule alone: the plan of the row decides, whatever the prompt is used for.
        $this->plan?->assertIdInPlan((int) $user->getId(), $modelId);
    }
}
