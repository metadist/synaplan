<?php

declare(strict_types=1);

namespace App\Seed;

use App\Repository\ModelRepository;
use App\Service\Model\PromptModelEligibilityValidator;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Moves every prompt pinned to a retired model onto the model that replaced it.
 *
 * {@see ModelRetirementSeeder} switches a retired row off and records its
 * successor. Chat follows that successor at read time, but the prompt keeps
 * the old BID in BPROMPTMETA. The frontend sends the whole metadata map on
 * each save, so that stale pin made unrelated edits fail, for example turning
 * on MCP tools for a system prompt pinned to Gemini 2.5 Pro.
 *
 * This runs right after the retirement seeder, on every deploy, for system
 * prompts and personal prompts alike. A pin whose chain ends without an
 * active model becomes "no pinned model", which is what chat already did with
 * it. A pin to a model an operator switched off without retiring it is left
 * alone: the operator may switch it back on.
 *
 * Idempotent: once repointed, no prompt names a retired BID, and a re-run
 * finds nothing to do.
 */
#[AsTaggedItem(priority: 335)]
final readonly class RetiredPromptModelSeeder implements SeederInterface
{
    public function __construct(
        private Connection $connection,
        private ModelRepository $modelRepository,
        private LoggerInterface $logger,
    ) {
    }

    public function label(): string
    {
        return 'prompt-model-retirements';
    }

    public function description(): string
    {
        return 'BPROMPTMETA — repoint prompt models retired upstream';
    }

    public function seed(): SeedResult
    {
        $updated = 0;

        foreach ($this->modelRepository->findRetiredIdsPinnedByPrompts() as $retiredId) {
            $replacement = $this->modelRepository->findLiveSuccessorId($retiredId)
                ?? PromptModelEligibilityValidator::NO_MODEL_OVERRIDE;

            $statement = $this->connection->prepare(<<<'SQL'
                UPDATE BPROMPTMETA
                   SET BMETAVALUE = :replacement
                 WHERE BMETAKEY = :key
                   AND CAST(BMETAVALUE AS UNSIGNED) = :retired
            SQL);
            $statement->bindValue('replacement', (string) $replacement);
            $statement->bindValue('key', 'aiModel');
            $statement->bindValue('retired', $retiredId);
            $rows = (int) $statement->executeStatement();
            $updated += $rows;

            $this->logger->info('Prompt model pins moved off a retired model', [
                'retired_model_id' => $retiredId,
                'replacement_model_id' => $replacement,
                'prompts' => $rows,
            ]);
        }

        return new SeedResult('prompt-model-retirements', 0, $updated);
    }
}
