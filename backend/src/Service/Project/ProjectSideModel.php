<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Service\Context\ModelContextWindow;
use App\Service\ModelConfigService;

/**
 * The model of a project's side calls: everything the board and the brief
 * ask in the background, and the typed line. They run on the person's memory
 * model, or on the chat model where there is none (owner, 2026-12-24): on
 * the chat model they were half of what a project turn costs (G20). One
 * place, so a later choice of another purpose changes one line. A model the
 * person picked for a single chat does not count: a side call belongs to the
 * project, not to that chat.
 */
final readonly class ProjectSideModel
{
    /** Room for a long list and for what a reasoning model thinks before it. */
    private const ANSWER_TOKENS = 8000;

    public function __construct(
        private ModelConfigService $models,
        private ModelContextWindow $windows,
    ) {
    }

    /**
     * @return array{model: ?string, provider: ?string, model_id: ?int}
     */
    public function for(int $userId): array
    {
        return $this->models->getMemoryModelConfig($userId);
    }

    /**
     * How long an answer of that model may be. A small model keeps three
     * quarters of its window for the question.
     */
    public function answerTokens(int $userId): int
    {
        $spec = $this->windows->forModel($this->for($userId)['model_id']);

        return min(self::ANSWER_TOKENS, $spec->maxOutputTokens, intdiv($spec->contextTokens, 4));
    }
}
