<?php

declare(strict_types=1);

namespace App\Service\Agent\Describe;

use App\AI\Service\AiFacade;
use App\AI\StructuredOutput\Schema\AgentDescriptionSchema;
use App\AI\StructuredOutput\StructuredOutputConfig;
use App\Entity\User;
use App\Service\Chat\Stream\TurnLimits;
use App\Service\Context\ModelContextWindow;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use Psr\Log\LoggerInterface;

/**
 * Asks the person's chat model which agent a sentence describes. It is one
 * question to a model like a message in a chat, so it counts as one. The answer is what the agent works by from then on, so it
 * is not a call for a smaller model. No model, no room in the budget, a failed
 * call or an answer that does not fit: the sentence itself is what the agent
 * is told.
 */
final readonly class AgentDescriptionReader
{
    private const USAGE_ACTION = 'MESSAGES';
    private const TEMPERATURE = 0.2;

    /** Room for the texts and for what a reasoning model thinks before them. */
    private const ANSWER_TOKENS = 6000;

    public function __construct(
        private AiFacade $ai,
        private ModelConfigService $models,
        private ModelContextWindow $windows,
        private TurnLimits $limits,
        private RateLimitService $rates,
        private StructuredOutputConfig $structuredOutput,
        private LoggerInterface $logger,
    ) {
    }

    public function read(User $user, string $sentence): AgentDescription
    {
        if (null !== $this->limits->errorFor($user)) {
            return AgentDescription::asTyped($sentence, DescribedAgent::ALLOWANCE_USED);
        }
        $reply = $this->ask($user, AgentDescriptionPrompt::build($sentence));

        return (null === $reply ? null : AgentDescription::fromReply($reply, $sentence)) ?? AgentDescription::asTyped($sentence);
    }

    private function ask(User $user, string $prompt): ?string
    {
        $userId = (int) $user->getId();
        $modelId = $this->models->getDefaultModel('CHAT', $userId);
        $provider = null === $modelId ? null : $this->models->getProviderForModel($modelId);
        $model = null === $modelId ? null : $this->models->getModelName($modelId);
        if (null === $provider || null === $model) {
            return null;
        }
        $window = $this->windows->forModel($modelId);
        $options = [
            'provider' => $provider,
            'model' => $model,
            'temperature' => self::TEMPERATURE,
            'max_tokens' => min(self::ANSWER_TOKENS, $window->maxOutputTokens, intdiv($window->contextTokens, 2)),
            'caller_meters' => true,
            'usage_action' => self::USAGE_ACTION,
        ];
        if ($this->structuredOutput->isEnabled($userId)) {
            $options['structured_output'] = AgentDescriptionSchema::build(DescribedStart::KINDS, DescribedStart::UNITS);
        }

        try {
            $response = $this->ai->chat(
                [['role' => 'system', 'content' => AgentDescriptionPrompt::INSTRUCTION], ['role' => 'user', 'content' => $prompt]],
                $userId,
                $options,
            );
            $content = is_string($response['content'] ?? null) ? $response['content'] : '';
            LegacyUsageWriter::record($this->rates, $user, self::USAGE_ACTION, [
                'provider' => $provider,
                'model' => $model,
                'model_id' => $modelId,
                'usage' => $response['usage'] ?? [],
                'response_text' => $content,
                'input_text' => $prompt,
            ]);

            return $content;
        } catch (\Throwable $e) {
            $this->logger->warning('AgentDescriptionReader: no answer, the sentence is used as it was typed', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
