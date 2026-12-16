<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Message;
use App\Service\Usage\TurnUsageRows;

/**
 * The run's own model calls under its answer. The streamed first call is the
 * answer's own usage already, so the row holds the rest of the run. Each run
 * owns one row: a second delivery of the same run replaces it.
 */
final class ChatRunUsage
{
    private const MICRO = 1_000_000;

    public static function attach(Message $message, ChatRunState $state): void
    {
        $micro = max(0, $state->costMicro - $state->streamedMicro);
        $tokens = max(0, $state->tokens - $state->streamedTokens);
        if (0 === $micro && 0 === $tokens) {
            return;
        }
        TurnUsageRows::put($message, self::owner($state->runId), [
            'promptTokens' => 0,
            'completionTokens' => 0,
            'totalTokens' => $tokens,
            'cost' => number_format($micro / self::MICRO, 6, '.', ''),
            'modelKey' => self::modelKey($state),
            'kind' => 'LLM',
            'priceKnown' => null !== $state->rates,
        ]);
    }

    public static function owner(string $runId): string
    {
        return 'run:'.$runId;
    }

    private static function modelKey(ChatRunState $state): string
    {
        $provider = strtolower(trim((string) $state->provider));
        $model = trim((string) $state->model);
        if ('' !== $provider && '' !== $model) {
            return $provider.':'.$model;
        }

        return '' !== $model ? $model : ('' !== $provider ? $provider : 'unknown');
    }
}
