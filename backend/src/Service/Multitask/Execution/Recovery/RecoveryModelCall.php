<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Recovery;

use App\AI\Service\AiFacade;
use App\Entity\User;
use App\Prompt\PromptCatalog;
use App\Repository\PromptRepository;
use App\Repository\UserRepository;
use App\Service\Exception\StreamCancelledException;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use Psr\Log\LoggerInterface;

/**
 * One short JSON answer from a model, for the steps that rescue a read.
 *
 * The instructions are an internal prompt: the database row of the topic, or
 * the built-in text when an install has no row yet. The model is the default
 * of the first given purpose that has a usable one. The usage is booked as
 * planning. Pressing Stop ends the turn; any other failure is an empty answer.
 */
final readonly class RecoveryModelCall
{
    public function __construct(
        private AiFacade $aiFacade,
        private PromptRepository $prompts,
        private ModelConfigService $models,
        private UserRepository $users,
        private RateLimitService $rateLimits,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $purposes default model purposes, the first configured one answers
     *
     * @return array<string, mixed> the decoded JSON object; empty when nothing usable came back
     */
    public function json(string $topic, array $purposes, string $payload, ?int $userId, int $maxTokens): array
    {
        $instructions = $this->instructions($topic);
        $modelId = $this->model($purposes, $userId);
        if (null === $instructions || null === $modelId) {
            return [];
        }
        $provider = $this->models->getProviderForModel($modelId);
        $modelName = $this->models->getModelName($modelId);
        if (null === $provider || null === $modelName) {
            return [];
        }

        try {
            $response = $this->aiFacade->chat([
                ['role' => 'system', 'content' => $instructions],
                ['role' => 'user', 'content' => $payload],
            ], $userId, [
                'provider' => $provider,
                'model' => $modelName,
                'temperature' => 0,
                'max_tokens' => $maxTokens,
                'disable_thinking' => true,
                // record() books this call as planning. Without the mark the
                // facade books the same tokens a second time.
                'caller_meters' => true,
            ]);
            $this->record($userId, $modelId, $response, $instructions."\n".$payload);
        } catch (StreamCancelledException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->info('RecoveryModelCall: no answer', ['topic' => $topic, 'error' => $e->getMessage()]);

            return [];
        }

        return $this->decode((string) ($response['content'] ?? ''));
    }

    /**
     * The first purpose with a usable model of its own. getDefaultModel()
     * picks an emergency model when a purpose has none, which would hide the
     * model of every later purpose, so it only decides when none has one.
     *
     * @param list<string> $purposes
     */
    private function model(array $purposes, ?int $userId): ?int
    {
        foreach ($purposes as $purpose) {
            $bound = $this->models->getConfiguredDefaultModel($purpose, $userId);
            if (null !== $bound && $this->models->isConfiguredModelUsable($bound)) {
                return $bound;
            }
        }

        return [] === $purposes ? null : $this->models->getDefaultModel($purposes[0], $userId);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $raw): array
    {
        $raw = trim($raw);
        $raw = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $raw);
        $decoded = json_decode($raw, true);

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
    }

    private function instructions(string $topic): ?string
    {
        try {
            $row = $this->prompts->findByTopic($topic, 0);
        } catch (\Throwable) {
            $row = null;
        }
        if (null !== $row && '' !== trim($row->getPrompt())) {
            return $row->getPrompt();
        }
        foreach (PromptCatalog::all() as $entry) {
            if ($topic === $entry['topic']) {
                return $entry['prompt'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $response
     * @param string               $sent     the prompt, for the estimate when the provider reports no tokens
     */
    private function record(?int $userId, int $modelId, array $response, string $sent): void
    {
        if (null === $userId || $userId <= 0) {
            return;
        }

        try {
            $user = $this->users->find($userId);
            if (!$user instanceof User) {
                return;
            }
            LegacyUsageWriter::record($this->rateLimits, $user, 'PLANNING', [
                'usage' => $response['usage'] ?? [],
                'model_id' => $modelId,
                'provider' => $response['provider'] ?? '',
                'model' => $response['model'] ?? '',
                'input_text' => $sent,
                'response_text' => is_string($response['content'] ?? null) ? $response['content'] : '',
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('RecoveryModelCall: failed to record usage', ['error' => $e->getMessage()]);
        }
    }
}
