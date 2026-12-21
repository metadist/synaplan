<?php

declare(strict_types=1);

namespace App\Service\Project\Brief;

use App\AI\Service\AiFacade;
use App\Entity\User;
use App\Service\Project\ProjectSideModel;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use Psr\Log\LoggerInterface;

/**
 * The one way the brief update reaches a model: the model of a project's
 * side calls ({@see ProjectSideModel}), paid from the person's budget and logged with the other
 * summaries of messages. No model, no room in the budget or
 * a failed call: no answer, and the brief stays as it is.
 */
final readonly class ProjectBriefCall
{
    /** Billed with the other summaries of messages. */
    private const USAGE_ACTION = 'MESSAGE_DIGEST';

    private const TEMPERATURE = 0.2;
    private const MAX_TOKENS = 2000;

    public function __construct(
        private AiFacade $ai,
        private ProjectSideModel $models,
        private RateLimitService $rates,
        private LoggerInterface $logger,
    ) {
    }

    public function ask(User $user, string $instruction, string $prompt): ?string
    {
        $userId = (int) $user->getId();
        if (!$this->rates->checkCostBudget($user)['allowed']) {
            return null;
        }
        $config = $this->models->for($userId);
        if (null === $config['provider'] || null === $config['model']) {
            return null;
        }

        try {
            $response = $this->ai->chat(
                [['role' => 'system', 'content' => $instruction], ['role' => 'user', 'content' => $prompt]],
                $userId,
                [
                    'provider' => $config['provider'],
                    'model' => $config['model'],
                    'temperature' => self::TEMPERATURE,
                    'max_tokens' => self::MAX_TOKENS,
                    'caller_meters' => true,
                    'usage_action' => self::USAGE_ACTION,
                ],
            );
            $content = \is_string($response['content'] ?? null) ? $response['content'] : null;
            LegacyUsageWriter::record($this->rates, $user, self::USAGE_ACTION, [
                'provider' => $config['provider'],
                'model' => $config['model'],
                'model_id' => $config['model_id'],
                'usage' => $response['usage'] ?? [],
                'response_text' => $content ?? '',
                'input_text' => $prompt,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBriefCall: the update call failed, the brief stays as it is', ['error' => $e->getMessage()]);

            return null;
        }

        return $content;
    }
}
