<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Stage;

use App\AI\StructuredOutput\Schema\ResearchCheckSchema;
use App\Service\Research\Run\ResearchInputBudget;

/**
 * Asks the checker model about cited statements, a few per call.
 *
 * The run's budget is asked once for every CheckBatches::PER_BUDGET calls,
 * and those are finished, so a report is not left half checked. A call
 * without an answer is repeated once after the others. Two in a row, or one
 * when the run's time is up, end the check. After a stop no further call is
 * paid, and the verdicts reached so far count.
 */
final readonly class CheckJudge
{
    private const UNANSWERED_CALLS = 2;

    public function __construct(
        private StageCall $calls,
        private ResearchInputBudget $budgets,
        private CheckBatches $batches = new CheckBatches(),
    ) {
    }

    /**
     * A statement without a verdict was not judged. A stage result ends the
     * run: it was stopped before any verdict, or another worker took it over.
     *
     * @param list<array{id: string, sentence: string, bare: string, passages: string}> $ask
     *
     * @return array<string, array{verdict: string, part: string, note: string}>|StageResult
     */
    public function verdicts(StageContext $ctx, array $ask): array|StageResult
    {
        $verdicts = [];
        $unanswered = 0;
        $chars = $this->budgets->tokens('checker', $ctx->roles->checkerWindow) * 4;
        foreach (array_chunk($this->batches->groups($ask, $chars), CheckBatches::PER_BUDGET) as $index => $groups) {
            if (!$ctx->state->budget->canCall() && !$ctx->stop->requested()) {
                if (0 === $index) {
                    $ctx->state->noteLimitHit();
                }
                break;
            }
            $first = count($groups);
            for ($next = 0; $next < count($groups); ++$next) {
                $called = $this->ask($ctx, $groups[$next]);
                if ($called->stop instanceof StageResult) {
                    return $called->stop;
                }
                $parsed = CheckVerdicts::parse($called->reply?->data, $groups[$next]);
                if (null !== $parsed) {
                    $verdicts += $parsed;
                    $unanswered = 0;
                    continue;
                }
                if ($ctx->stop->requested()) {
                    return [] === $verdicts ? StageEnds::stopped($ctx) ?? $verdicts : $verdicts;
                }
                if (self::UNANSWERED_CALLS === ++$unanswered || 0 === $ctx->state->budget->secondsLeft()) {
                    return $verdicts;
                }
                if ($next < $first) {
                    $groups[] = $groups[$next];
                }
            }
        }

        return $verdicts;
    }

    /**
     * @param list<array{id: string, sentence: string, bare: string, passages: string}> $group
     */
    private function ask(StageContext $ctx, array $group): StageCallResult
    {
        return $this->calls->once(
            $ctx,
            'checker',
            $ctx->roles->checker,
            ResearchPrompts::fill('tools:research_check', []),
            CheckVerdicts::ask($group),
            ResearchCheckSchema::build(array_column($group, 'id')),
            begun: true,
        );
    }
}
