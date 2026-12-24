<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\AI\Service\AiFacade;
use App\AI\StructuredOutput\Schema\ProjectBoardSchema;
use App\AI\StructuredOutput\StructuredOutputConfig;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\Entity\User;
use App\Service\ModelConfigService;
use App\Service\Project\ProjectSideModel;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use Psr\Log\LoggerInterface;

/**
 * The one way the board's extraction reaches a model: the model of a
 * project's side calls ({@see ProjectSideModel}), paid from the person's
 * budget. No model, no room in the budget or a failed call: no
 * answer, and the board stays as it is.
 */
final readonly class ProjectBoardCall
{
    /** Billed with the other summaries of messages. */
    private const USAGE_ACTION = 'MESSAGE_DIGEST';

    private const TEMPERATURE = 0.1;
    private const MAX_TOKENS = 2000;

    public function __construct(
        private AiFacade $ai,
        private ProjectSideModel $models,
        private ModelConfigService $catalog,
        private RateLimitService $rates,
        private StructuredOutputConfig $structuredOutput,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param bool $again     the exchange comes with the list of what the person turned down, so an item may name an entry of it
     * @param int  $maxTokens the longest answer; a file holds more than an exchange
     */
    public function ask(User $user, string $instruction, string $prompt, bool $again = false, int $maxTokens = self::MAX_TOKENS): ?string
    {
        return $this->run($user, $instruction, $prompt, null, ProjectBoardSchema::build($again), $maxTokens)['content'] ?? null;
    }

    /** The same call for another question about the board, with the shape its answer takes. */
    public function askFor(User $user, string $instruction, string $prompt, StructuredOutputSchema $schema): ?string
    {
        return $this->run($user, $instruction, $prompt, null, $schema)['content'] ?? null;
    }

    /**
     * The same call with what it was charged.
     *
     * @param int|null $modelId another model than the one of a project's side calls, for the board eval only
     *
     * @return array{content: ?string, cost: float}|null
     */
    public function priced(User $user, string $instruction, string $prompt, ?int $modelId = null, bool $again = false): ?array
    {
        return $this->run($user, $instruction, $prompt, $modelId, ProjectBoardSchema::build($again));
    }

    /**
     * @return array{content: ?string, cost: float}|null
     */
    private function run(User $user, string $instruction, string $prompt, ?int $modelId, StructuredOutputSchema $schema, int $maxTokens = self::MAX_TOKENS): ?array
    {
        $userId = (int) $user->getId();
        if (!$this->rates->checkCostBudget($user)['allowed']) {
            return null;
        }
        $config = null === $modelId ? $this->models->for($userId) : [
            'model' => $this->catalog->getModelName($modelId),
            'provider' => $this->catalog->getProviderForModel($modelId),
            'model_id' => $modelId,
        ];
        if (null === $config['provider'] || null === $config['model']) {
            return null;
        }
        $options = [
            'provider' => $config['provider'],
            'model' => $config['model'],
            'temperature' => self::TEMPERATURE,
            'max_tokens' => $maxTokens,
            'caller_meters' => true,
            'usage_action' => self::USAGE_ACTION,
        ];
        if ($this->structuredOutput->isEnabled($userId)) {
            $options['structured_output'] = $schema;
        }

        try {
            $response = $this->ai->chat(
                [['role' => 'system', 'content' => $instruction], ['role' => 'user', 'content' => $prompt]],
                $userId,
                $options,
            );
            $content = \is_string($response['content'] ?? null) ? $response['content'] : null;
            $recorded = LegacyUsageWriter::record($this->rates, $user, self::USAGE_ACTION, [
                'provider' => $config['provider'],
                'model' => $config['model'],
                'model_id' => $config['model_id'],
                'usage' => $response['usage'] ?? [],
                'response_text' => $content ?? '',
                'input_text' => $prompt,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBoardCall: the extraction call failed, the board stays as it is', ['error' => $e->getMessage()]);

            return null;
        }

        return ['content' => $content, 'cost' => (float) $recorded->chargedCost];
    }
}
