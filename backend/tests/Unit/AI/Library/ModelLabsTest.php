<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Library;

use App\AI\Library\ModelLabs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModelLabsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function labs(): iterable
    {
        yield 'Qwen' => ['qwen/qwen4-35b-a3b', 'alibaba'];
        yield 'Qwen on Hugging Face' => ['Qwen/Qwen4-35B-A3B', 'alibaba'];
        yield 'Z.ai' => ['z-ai/glm-5.3', 'zhipu'];
        yield 'Z.ai on Hugging Face' => ['zai-org/GLM-5.3', 'zhipu'];
        yield 'Moonshot' => ['moonshotai/kimi-k3.1-pro', 'moonshot'];
        yield 'DeepSeek on Hugging Face' => ['deepseek-ai/DeepSeek-V4', 'deepseek'];
        yield 'Meta Llama' => ['meta-llama/llama-5-70b', 'meta'];
        yield 'Mistral' => ['mistralai/mistral-large', 'mistral'];
        yield 'unknown author as written' => ['inclusionAI/Ling-3.0', 'inclusionai'];
        yield 'no author' => ['chatterbox-turbo', ''];
    }

    #[DataProvider('labs')]
    public function testLab(string $modelId, string $lab): void
    {
        $this->assertSame($lab, ModelLabs::lab($modelId));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function groupKeys(): iterable
    {
        yield 'lower case' => ['Qwen/Qwen4-35B-A3B', 'qwen/qwen4-35b-a3b'];
        yield 'variant dropped' => ['meta/muse-ember-1.1:free', 'meta/muse-ember-1.1'];
        yield 'host pin dropped' => ['zai-org/GLM-5.3:baseten', 'zai-org/glm-5.3'];
        yield 'OpenRouter author spelled as on Hugging Face' => ['z-ai/glm-5.3', 'zai-org/glm-5.3'];
        yield 'DeepSeek' => ['deepseek/deepseek-v4-pro', 'deepseek-ai/deepseek-v4-pro'];
        yield 'MiniMax' => ['minimax/minimax-m3.1-flash', 'minimaxai/minimax-m3.1-flash'];
        yield 'no author' => ['Some-Model', 'some-model'];
    }

    #[DataProvider('groupKeys')]
    public function testGroupKey(string $modelId, string $groupKey): void
    {
        $this->assertSame($groupKey, ModelLabs::groupKey($modelId));
    }
}
