<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Library\Source;

use App\AI\Library\ListedHost;
use App\AI\Library\ListedModel;
use App\AI\Library\Source\HuggingFaceModelSource;
use App\Tests\Unit\AI\Library\LibraryTestKit;
use PHPUnit\Framework\TestCase;

final class HuggingFaceModelSourceTest extends TestCase
{
    use LibraryTestKit;

    private const MODELS = 'https://router.huggingface.co/v1/models';

    public function testEveryLiveHostIsOneListedModelPinnedToThatHost(): void
    {
        $listing = $this->source()->listing();

        $this->assertTrue($listing->ok);
        $this->assertSame(
            ['Qwen/Qwen4-35B-A3B:featherless-ai', 'Qwen/Qwen4-35B-A3B:io-net', 'zai-org/GLM-5.3:amazon-bedrock', 'zai-org/GLM-5.3:baseten'],
            array_map(static fn (ListedModel $model): string => $model->providerId, $listing->models),
        );
        $this->assertSame([], array_values(array_filter($this->requests[0]['headers'], static fn (string $header): bool => str_starts_with(strtolower($header), 'authorization'))), 'the router list is public');
    }

    public function testMapsOneHost(): void
    {
        $model = $this->source()->listing()->find('Qwen/Qwen4-35B-A3B:io-net');

        $this->assertNotNull($model);
        $this->assertSame('huggingface', $model->source);
        $this->assertSame('Qwen4 35B A3B', $model->name);
        $this->assertSame('alibaba', $model->lab);
        $this->assertSame('qwen/qwen4-35b-a3b', $model->groupKey);
        $this->assertSame(['chat', 'pic2text'], $model->capabilities->tasks);
        $this->assertSame(['tool_use', 'vision', 'reasoning', 'structured_output'], $model->capabilities->features);
        $this->assertSame(262144, $model->capabilities->contextWindow, 'the host limit, not the model maximum');
        $this->assertSame(65536, $model->capabilities->maxOutput);
        $this->assertSame(['none', 'low', 'high', 'xhigh'], $model->capabilities->reasoningLevels);
        $this->assertSame('high', $model->capabilities->reasoningDefault);
        $this->assertSame(0.06, $model->prices->in);
        $this->assertSame(0.36, $model->prices->out);
        $this->assertSame(0.003, $model->prices->cacheRead);
        $this->assertSame('fp8', $model->facts->quantization);
        $this->assertNull($model->facts->zeroRetention, 'the router does not say');
        $this->assertNull($model->facts->jurisdiction);
        $this->assertCount(1, $model->hosts);
        $this->assertSame('io-net', $model->hosts[0]->id);
        $this->assertSame(99.32, $model->hosts[0]->uptimeDay);

        $featherless = $this->source()->listing()->find('Qwen/Qwen4-35B-A3B:featherless-ai');
        $this->assertNotNull($featherless);
        $this->assertSame(['tool_use', 'vision', 'reasoning'], $featherless->capabilities->features, 'this host has no structured output');
    }

    public function testReadsTheCacheWriteMultiplierPerHost(): void
    {
        $bedrock = $this->source()->listing()->find('zai-org/GLM-5.3:amazon-bedrock');

        $this->assertNotNull($bedrock);
        $this->assertSame('zhipu', $bedrock->lab);
        $this->assertSame('zai-org/glm-5.3', $bedrock->groupKey);
        $this->assertSame(1.25, $bedrock->prices->cacheWriteMultiplier, 'cache write $2.10 over input $1.68');
        $this->assertNull($bedrock->facts->quantization);
        $this->assertSame(['low', 'high', 'max'], $bedrock->capabilities->reasoningLevels);
    }

    public function testAHostThatIsNotLiveOrHasNoPriceIsLeftOut(): void
    {
        $body = json_decode(self::fixture('hf-models.json'), true, flags: JSON_THROW_ON_ERROR);
        $body['data'][0]['providers'][0]['status'] = 'staging';
        unset($body['data'][1]['providers'][1]['pricing']);
        $source = $this->source([self::MODELS => json_encode($body, JSON_THROW_ON_ERROR)]);
        $ids = array_map(static fn (ListedModel $model): string => $model->providerId, $source->listing()->models);

        $this->assertSame(['Qwen/Qwen4-35B-A3B:io-net', 'zai-org/GLM-5.3:amazon-bedrock'], $ids);
    }

    public function testModelsWithoutALiveHostAreAFailedRead(): void
    {
        $body = json_decode(self::fixture('hf-models.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($body['data'] as $m => $model) {
            foreach (array_keys($model['providers']) as $h) {
                $body['data'][$m]['providers'][$h]['status'] = 'error';
            }
        }

        $listing = $this->source([self::MODELS => json_encode($body, JSON_THROW_ON_ERROR)])->listing();

        $this->assertFalse($listing->ok);
        $this->assertSame('router.huggingface.co answered 2 rows and none could be read', $listing->error);
    }

    public function testHostsOfAModelComeFromTheListing(): void
    {
        $source = $this->source();

        $byModel = $source->hosts('Qwen/Qwen4-35B-A3B');
        $byPin = $source->hosts('Qwen/Qwen4-35B-A3B:io-net');

        $this->assertNotNull($byModel);
        $this->assertSame(['featherless-ai', 'io-net'], array_map(static fn (ListedHost $host): string => $host->id, $byModel));
        $this->assertEquals($byModel, $byPin);
        $this->assertSame([], $source->hosts('no-such/model'));
        $this->assertCount(1, $this->requests, 'hosts read the cached listing');
    }

    public function testHostsAreUnknownWhenTheListCannotBeRead(): void
    {
        $this->assertNull($this->source([self::MODELS => 502])->hosts('Qwen/Qwen4-35B-A3B'));
    }

    public function testIsUsableFollowsTheKey(): void
    {
        $this->assertTrue((new HuggingFaceModelSource($this->fetcher([]), $this->listingCache(), $this->connection(true)))->isUsable());
        $this->assertFalse((new HuggingFaceModelSource($this->fetcher([]), $this->listingCache(), $this->connection(false)))->isUsable());
    }

    /**
     * @param array<string, string|int>|null $answers
     */
    private function source(?array $answers = null): HuggingFaceModelSource
    {
        return new HuggingFaceModelSource($this->fetcher($answers ?? [self::MODELS => 'hf-models.json']), $this->listingCache(), $this->connection());
    }
}
