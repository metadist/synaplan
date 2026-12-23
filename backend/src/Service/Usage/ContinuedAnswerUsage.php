<?php

declare(strict_types=1);

namespace App\Service\Usage;

use App\Entity\Message;

/**
 * What the earlier parts of a continued answer cost. "Continue response"
 * writes onto the answer it continues, and the answer holds one chat call:
 * the last one. Each earlier call moves into a row of its own first, so the
 * answer keeps the sum of all parts and the model each part was billed for.
 */
final class ContinuedAnswerUsage
{
    private const OWNER = 'part:';

    /**
     * Move the answer's chat call into a row, so the call of the next part
     * can take its place. Call it before anything of that part is stored.
     */
    public static function setAside(Message $answer): void
    {
        $usage = json_decode((string) $answer->getMeta('ai_chat_usage'), true);
        $usage = \is_array($usage) ? $usage : [];
        $cost = trim((string) $answer->getMeta('ai_chat_cost'));
        if ([] === $usage && '' === $cost) {
            return;
        }

        $prompt = (int) ($usage['prompt_tokens'] ?? 0);
        $completion = (int) ($usage['completion_tokens'] ?? 0);
        TurnUsageRows::put($answer, self::nextOwner($answer), [
            'promptTokens' => $prompt,
            'completionTokens' => $completion,
            'totalTokens' => (int) ($usage['total_tokens'] ?? ($prompt + $completion)),
            'cost' => '' !== $cost ? $cost : '0',
            'modelKey' => RecordedUsage::modelKey($answer->getMeta('ai_chat_provider'), $answer->getMeta('ai_chat_model')),
            'kind' => 'LLM',
            'priceKnown' => '0' !== $answer->getMeta('ai_chat_price_known'),
        ]);

        // Emptied, not removed: the next part writes the same keys again. A
        // part without usage of its own must not count this one twice.
        foreach (['ai_chat_usage' => '', 'ai_chat_cost' => '', 'ai_chat_price_known' => '1'] as $key => $empty) {
            if (null !== $answer->getMeta($key)) {
                $answer->setMeta($key, $empty);
            }
        }
    }

    /**
     * The chat cost of every part of the answer; the stored cost as it is
     * when the answer was never continued.
     */
    public static function chatCost(Message $answer): ?string
    {
        $cost = $answer->getMeta('ai_chat_cost');
        $parts = TurnUsageRows::ownedBy($answer, self::OWNER);
        if ([] === $parts) {
            return $cost;
        }

        $sum = (float) $cost;
        foreach ($parts as $part) {
            $sum += (float) ($part['cost'] ?? 0);
        }

        return number_format($sum, 6, '.', '');
    }

    private static function nextOwner(Message $answer): string
    {
        return self::OWNER.(\count(TurnUsageRows::ownedBy($answer, self::OWNER)) + 1);
    }
}
