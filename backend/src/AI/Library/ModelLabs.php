<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * The lab behind a model id and the key that groups one model across
 * sources (02 §2.2). Both come from the author prefix (`qwen/…`).
 */
final class ModelLabs
{
    /**
     * Author prefix → lab, spelled as the catalog's `meta.family`. An
     * unknown prefix is used as written.
     */
    private const LABS = [
        'anthropic' => 'anthropic',
        'deepseek' => 'deepseek',
        'deepseek-ai' => 'deepseek',
        'google' => 'google',
        'meta' => 'meta',
        'meta-llama' => 'meta',
        'minimax' => 'minimax',
        'minimaxai' => 'minimax',
        'mistralai' => 'mistral',
        'moonshotai' => 'moonshot',
        'openai' => 'openai',
        'qwen' => 'alibaba',
        'x-ai' => 'xai',
        'z-ai' => 'zhipu',
        'zai-org' => 'zhipu',
    ];

    /**
     * OpenRouter and TensorX author prefixes that differ from the model's
     * Hugging Face organization. Read from the OpenRouter rows that carry a
     * `hugging_face_id` (W1), so `z-ai/glm-5.3` on TensorX groups with
     * `zai-org/GLM-5.3` on the Hugging Face router.
     */
    private const HUGGING_FACE_ORGS = [
        'deepseek' => 'deepseek-ai',
        'liquid' => 'liquidai',
        'minimax' => 'minimaxai',
        'stepfun' => 'stepfun-ai',
        'xiaomi' => 'xiaomimimo',
        'z-ai' => 'zai-org',
    ];

    public static function lab(string $modelId): string
    {
        $author = self::author($modelId);

        return self::LABS[$author] ?? $author;
    }

    /**
     * Lower case, without a `:variant` or `:host` suffix, the author prefix
     * spelled as on Hugging Face.
     */
    public static function groupKey(string $modelId): string
    {
        $key = strtolower(trim($modelId));
        $colon = strpos($key, ':');
        if (false !== $colon) {
            $key = substr($key, 0, $colon);
        }

        $slash = strpos($key, '/');
        if (false === $slash) {
            return $key;
        }

        $author = substr($key, 0, $slash);

        return (self::HUGGING_FACE_ORGS[$author] ?? $author).substr($key, $slash);
    }

    private static function author(string $modelId): string
    {
        $slash = strpos($modelId, '/');

        return false === $slash ? '' : strtolower(trim(substr($modelId, 0, $slash)));
    }
}
