<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Library\Source;

use App\AI\Library\ListedModel;
use App\AI\Library\Source\TensorXModelSource;
use App\Tests\Unit\AI\Library\LibraryTestKit;
use PHPUnit\Framework\TestCase;

final class TensorXModelSourceTest extends TestCase
{
    use LibraryTestKit;

    private const MODELS = 'https://api.tensorx.ai/v1/models';
    private const FAKE_KEY = 'tx-test-not-a-real-key';

    public function testListsPricedChatAndEmbeddingModelsAndLeavesOutSpeech(): void
    {
        $listing = $this->source()->listing();

        $this->assertTrue($listing->ok);
        $ids = array_map(static fn (ListedModel $model): string => $model->providerId, $listing->models);
        sort($ids);
        $this->assertSame(['qwen/qwen3-embedding-8b', 'qwen/qwen4-35b-a3b', 'z-ai/glm-5.3', 'z-ai/glm-5.3-flash'], $ids, 'the two speech models list no price and no chat mode');
        $embedding = $listing->find('qwen/qwen3-embedding-8b');
        $this->assertNotNull($embedding);
        $this->assertSame(['vectorize'], $embedding->capabilities->tasks);
    }

    public function testMapsOneModel(): void
    {
        $flash = $this->source()->listing()->find('z-ai/glm-5.3-flash');

        $this->assertNotNull($flash);
        $this->assertSame('tensorx', $flash->source);
        $this->assertSame('GLM 5.3 Flash', $flash->name);
        $this->assertSame('zhipu', $flash->lab);
        $this->assertSame('zai-org/glm-5.3-flash', $flash->groupKey, 'groups with the Hugging Face id');
        $this->assertSame(['chat', 'pic2text'], $flash->capabilities->tasks);
        $this->assertSame(['tool_use', 'vision', 'reasoning'], $flash->capabilities->features);
        $this->assertSame(1048576, $flash->capabilities->contextWindow);
        $this->assertSame(64000, $flash->capabilities->maxOutput);
        $this->assertSame(0.2, $flash->prices->in);
        $this->assertSame(0.5, $flash->prices->out);
        $this->assertSame(0.05, $flash->prices->cacheRead);
        $this->assertTrue($flash->facts->zeroRetention);
        $this->assertSame('EU', $flash->facts->jurisdiction);
        $this->assertSame('fp8', $flash->facts->quantization);
        $this->assertSame([], $flash->hosts);

        $glm = $this->source()->listing()->find('z-ai/glm-5.3');
        $this->assertNotNull($glm);
        $this->assertSame(['chat'], $glm->capabilities->tasks, 'TensorX lists no image input for GLM 5.3');
        $this->assertSame(['tool_use', 'reasoning'], $glm->capabilities->features);
    }

    public function testSendsTheKeyAsABearer(): void
    {
        $this->source()->listing();

        $this->assertSame([self::MODELS], $this->requestedUrls());
        $this->assertContains('Authorization: Bearer '.self::FAKE_KEY, $this->requests[0]['headers']);
    }

    public function testWithoutAKeyNothingIsRequested(): void
    {
        $listing = (new TensorXModelSource($this->fetcher([self::MODELS => 'tensorx-models.json']), $this->listingCache(), $this->connection(false), $this->keyStore(null, false)))->listing();

        $this->assertFalse($listing->ok);
        $this->assertSame([], $listing->models);
        $this->assertSame('TensorX has no key; its model list needs one', $listing->error);
        $this->assertSame([], $this->requests);
    }

    public function testARefusedKeyIsAFailedRead(): void
    {
        $listing = $this->source([self::MODELS => 401])->listing();

        $this->assertFalse($listing->ok);
        $this->assertSame('api.tensorx.ai answered HTTP 401', $listing->error);
        $this->assertStringNotContainsString(self::FAKE_KEY, (string) $listing->error);
    }

    public function testARowOfTheWrongShapeIsSkipped(): void
    {
        $body = json_encode(['data' => [
            ['id' => 'odd/mode', 'mode' => ['chat'], 'pricing' => ['input_usd_per_million' => 1, 'output_usd_per_million' => 2]],
            ['id' => 'odd/price', 'mode' => 'chat', 'pricing' => ['input_usd_per_million' => '1', 'output_usd_per_million' => 2]],
            ['id' => 'fine/model', 'mode' => 'chat', 'pricing' => ['input_usd_per_million' => 1, 'output_usd_per_million' => 2]],
        ]], JSON_THROW_ON_ERROR);

        $listing = $this->source([self::MODELS => $body])->listing();

        $this->assertTrue($listing->ok);
        $this->assertSame(['fine/model'], array_map(static fn (ListedModel $model): string => $model->providerId, $listing->models));
    }

    public function testAListOfOnlySpeechModelsIsAFailedRead(): void
    {
        $listing = $this->source([self::MODELS => '{"data":[{"id":"chatterbox-turbo","mode":"audio_speech","pricing":null}]}'])->listing();

        $this->assertFalse($listing->ok);
        $this->assertSame('api.tensorx.ai answered 1 row and none could be read', $listing->error);
    }

    public function testTensorXListsNoHosts(): void
    {
        $this->assertNull($this->source()->hosts('z-ai/glm-5.3'));
    }

    /**
     * @param array<string, string|int>|null $answers
     */
    private function source(?array $answers = null): TensorXModelSource
    {
        return new TensorXModelSource(
            $this->fetcher($answers ?? [self::MODELS => 'tensorx-models.json']),
            $this->listingCache(),
            $this->connection(),
            $this->keyStore(self::FAKE_KEY),
        );
    }
}
