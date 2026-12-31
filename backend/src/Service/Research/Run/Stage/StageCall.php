<?php

declare(strict_types=1);

namespace App\Service\Research\Run\Stage;

use App\AI\StructuredOutput\StructuredOutputSchema;
use App\Service\Research\Run\ResearchStatus;
use App\Service\Run\RunClaim;

/**
 * One paid call, and a single retry when the answer is not the JSON shape.
 * Stop ends the run; an exhausted budget ends the gathering and sends it
 * to the report. A model that does not answer does not end it either: the
 * reply comes back unusable and the stage continues with what the run
 * already has. A model that cannot be resolved is not retried.
 */
final readonly class StageCall
{
    /** @var array<string, string> */
    private const LEDGER_ROLE = [
        'sorting' => 'sorter',
        'planning' => 'lead',
        'reading' => 'reader',
        'writing' => 'writer',
        'checker' => 'checker',
    ];

    public function __construct(private ResearchModelCaller $models)
    {
    }

    /**
     * @param \Closure(string): void|null $onText hears a plain answer piece by piece as the model writes it
     * @param bool                        $begun  the call finishes work the budget already let begin: the budget is not
     *                                            asked again, and the call still counts. After a stop it is not made
     *                                            and comes back unanswered, so the caller can finish what it has
     */
    public function once(
        StageContext $ctx,
        string $role,
        int $modelId,
        string $system,
        string $user,
        ?StructuredOutputSchema $schema,
        ?\Closure $onText = null,
        bool $begun = false,
    ): StageCallResult {
        $reply = $this->attempt($ctx, $role, $modelId, $system, $user, $schema, $onText, $begun);
        if ($reply instanceof StageResult) {
            return StageCallResult::stop($reply);
        }
        if (self::usable($reply, $schema)) {
            return StageCallResult::reply($reply);
        }
        if (!$reply->called || null === $schema) {
            return StageCallResult::reply($reply);
        }

        $retry = $this->attempt($ctx, $role, $modelId, $system."\n\nReturn JSON only, in the required shape.", $user, $schema, begun: $begun);
        if ($retry instanceof StageResult) {
            return StageCallResult::stop($retry);
        }

        return StageCallResult::reply($retry);
    }

    private function attempt(
        StageContext $ctx,
        string $role,
        int $modelId,
        string $system,
        string $user,
        ?StructuredOutputSchema $schema,
        ?\Closure $onText = null,
        bool $begun = false,
    ): ResearchModelReply|StageResult {
        if ($begun && $ctx->stop->requested()) {
            return ResearchModelReply::failed();
        }
        // Writing and checking keep the run alive on a spent budget: no
        // work begins over the cap, and the caller falls back to what the
        // run already has. A stop still ends the run below.
        if (!$begun
            && !$ctx->stop->requested()
            && !$ctx->state->budget->canCall()
            && in_array($ctx->state->status, [ResearchStatus::Writing, ResearchStatus::Checking], true)) {
            $ctx->state->noteLimitHit();

            return ResearchModelReply::failed();
        }
        $blocked = $begun ? null : StageEnds::beforeCall($ctx);
        if ($blocked instanceof StageResult) {
            return $blocked;
        }
        $lease = $ctx->lease;
        // The token is gone, so this step must not pay for another call.
        // The checkpoint cannot land, and the reaper still owns the run.
        if ($lease instanceof RunClaim && !$lease->renew()) {
            return new StageResult('done');
        }

        $reply = $this->models->answer($ctx->state->ref->userId, $modelId, $system, $user, $schema, $onText, $lease);
        if ($reply->called) {
            $ctx->state->budget->spend('calls');
            if (null !== $reply->cost) {
                $ctx->state->budget->addCost($reply->cost);
            }
            if (null !== $reply->usage) {
                $ctx->state->spend->add($role, $reply->modelKey, $reply->usage);
            }
            $ledgerRole = self::LEDGER_ROLE[$role] ?? null;
            if (null !== $ledgerRole && '' !== $reply->modelKey) {
                $ctx->state->ledger->setModel($ledgerRole, $reply->modelKey);
            }
        }

        return $reply;
    }

    /**
     * One prose call. A model that answers nothing does not end the run:
     * the caller keeps the text it already has. A stop or an exhausted
     * budget still ends it.
     */
    public function prose(
        StageContext $ctx,
        string $role,
        int $modelId,
        string $system,
        string $user,
    ): ResearchModelReply|StageResult|null {
        $reply = $this->attempt($ctx, $role, $modelId, $system, $user, null);
        if ($reply instanceof StageResult) {
            return $reply;
        }
        if (!$reply->ok || '' === trim($reply->text)) {
            return null;
        }

        return $reply;
    }

    private static function usable(ResearchModelReply $reply, ?StructuredOutputSchema $schema): bool
    {
        if (!$reply->ok) {
            return false;
        }

        return null === $schema || is_array($reply->data);
    }
}
