<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\OpenAI;

use App\AI\Exception\NoImageException;
use App\AI\Exception\ProviderException;
use App\AI\Provider\OpenAI\OpenAIImageGeneration;
use App\Tests\Characterization\Support\OpenAIFixtures;
use OpenAI\Responses\Images\CreateResponse;
use OpenAI\Testing\Enums\OverrideStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OpenAIImageGenerationTest extends TestCase
{
    use OpenAIApiDouble;

    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACklEQVR4nGMAAQAABQABDQottAAAAABJRU5ErkJggg==';

    public function testDallEGoesThroughTheSdkWithItsDefaults(): void
    {
        $images = new OpenAIImageGeneration($this->api([OpenAIFixtures::json(CreateResponse::fake(['data' => [['url' => 'https://example.test/a.png', 'revised_prompt' => 'A bike', 'b64_json' => null]]], null, OverrideStrategy::Replace)->toArray())]), new NullLogger());

        self::assertSame('https://example.test/a.png', $images->generateImage('A bike')[0]['url']);
        self::assertSame(['model' => 'dall-e-3', 'prompt' => 'A bike', 'n' => 1, 'size' => '1024x1024', 'quality' => 'standard', 'style' => 'vivid'], $this->sdk->requests()[0]['body']);
    }

    public function testGptImageGoesThroughCurlWithItsQualityMapped(): void
    {
        $images = new OpenAIImageGeneration($this->api(curlAnswers: [[(string) json_encode(['data' => [['b64_json' => self::PIXEL]]]), 200, '']]), new NullLogger());

        $result = $images->generateImage('A bike', ['model' => 'gpt-image-1', 'quality' => 'hd']);

        self::assertSame('data:image/png;base64,'.self::PIXEL, $result[0]['url']);
        self::assertSame(['https://api.openai.com/v1/images/generations', 'high', 120], [$this->curlRequests[0]['url'], $this->curlRequests[0]['body']['quality'], $this->curlRequests[0]['timeout']]);
    }

    public function testAttachedImagesGoToTheResponsesApiWithTheImageTool(): void
    {
        $photo = sys_get_temp_dir().'/openai-image-'.bin2hex(random_bytes(4)).'.png';
        file_put_contents($photo, base64_decode(self::PIXEL));
        $images = new OpenAIImageGeneration($this->api(httpResponses: [new MockResponse((string) json_encode(['output' => [['type' => 'image_generation_call', 'result' => self::PIXEL, 'size' => '1024x1536']]]))]), new NullLogger());

        try {
            $result = $images->generateImage('Make it blue', ['model' => 'gpt-image-1', 'images' => [$photo]]);
        } finally {
            unlink($photo);
        }

        $body = $this->http->requests()[0]['body'];
        self::assertSame('1024x1536', $result[0]['size']);
        self::assertSame(['gpt-6.1-terra', ['type' => 'image_generation', 'model' => 'gpt-image-1']], [$body['model'], $body['tools'][0]]);
        self::assertSame('input_image', $body['input'][0]['content'][1]['type']);
    }

    public function testTheImagesApiUsageRidesOnTheFirstImage(): void
    {
        $usage = ['input_tokens' => 12, 'input_tokens_details' => ['text_tokens' => 12, 'image_tokens' => 0], 'output_tokens' => 439, 'total_tokens' => 451];
        $images = new OpenAIImageGeneration($this->api(curlAnswers: [[(string) json_encode(['data' => [['b64_json' => self::PIXEL], ['b64_json' => self::PIXEL]], 'usage' => $usage]), 200, '']]), new NullLogger());

        $result = $images->generateImage('A bike', ['model' => 'gpt-image-2.6-flare', 'n' => 2]);

        self::assertSame(['text_in' => 12, 'out' => 439], $result[0]['token_usage']);
        self::assertArrayNotHasKey('token_usage', $result[1]);
    }

    public function testAnAnswerWithoutUsageCarriesNoTokens(): void
    {
        $images = new OpenAIImageGeneration($this->api(curlAnswers: [[(string) json_encode(['data' => [['b64_json' => self::PIXEL]]]), 200, '']]), new NullLogger());

        self::assertArrayNotHasKey('token_usage', $images->generateImage('A bike', ['model' => 'gpt-image-2.6-flare'])[0]);
    }

    public function testTheResponsesApiReportsTheImageToolAndTheModelThatCalledIt(): void
    {
        $photo = sys_get_temp_dir().'/openai-image-'.bin2hex(random_bytes(4)).'.png';
        file_put_contents($photo, base64_decode(self::PIXEL));
        $answer = [
            'output' => [['type' => 'image_generation_call', 'result' => self::PIXEL]],
            'usage' => ['input_tokens' => 300, 'input_tokens_details' => ['cached_tokens' => 100, 'cache_write_tokens' => 150], 'output_tokens' => 40],
            'tool_usage' => ['image_gen' => [
                'input_tokens' => 1080,
                'input_tokens_details' => ['text_tokens' => 80, 'image_tokens' => 1000],
                'cached_tokens_details' => ['cached_text_tokens' => 0, 'cached_image_tokens' => 500],
                'output_tokens' => 1756,
            ]],
        ];
        $images = new OpenAIImageGeneration($this->api(httpResponses: [new MockResponse((string) json_encode($answer))]), new NullLogger());

        try {
            $result = $images->generateImage('Make it blue', ['model' => 'gpt-image-2.6-flare', 'images' => [$photo]]);
        } finally {
            unlink($photo);
        }

        self::assertSame([
            'text_in' => 80,
            'image_in' => 1000,
            'cached_image_in' => 500,
            'out' => 1756,
            'wrapper_model' => 'gpt-6.1-terra',
            'wrapper_in' => 300,
            'wrapper_cached_in' => 100,
            'wrapper_written_in' => 150,
            'wrapper_out' => 40,
        ], $result[0]['token_usage']);
    }

    public function testAModeratedPromptIsABlockedRequestNotAnOutage(): void
    {
        $refusal = (string) json_encode(['error' => ['message' => 'Your request was rejected by the safety system.', 'type' => 'image_generation_user_error', 'code' => 'moderation_blocked']]);
        $images = new OpenAIImageGeneration($this->api(curlAnswers: [[$refusal, 400, '']]), new NullLogger());

        try {
            $images->generateImage('something moderated', ['model' => 'gpt-image-2.5-flare']);
            self::fail('A moderated prompt must throw.');
        } catch (NoImageException $e) {
            self::assertSame(['SAFETY', 'moderation_blocked', 'openai'], [$e->getContext()['block_reason'] ?? null, $e->getContext()['provider_code'] ?? null, $e->getProviderName()]);
        }
    }

    public function testAModeratedDallEPromptIsABlockedRequestToo(): void
    {
        $images = new OpenAIImageGeneration($this->api([OpenAIFixtures::error(400, 'Your request was rejected by the safety system.', 'invalid_request_error', 'content_policy_violation')]), new NullLogger());

        try {
            $images->generateImage('something moderated', ['model' => 'dall-e-3']);
            self::fail('A moderated prompt must throw.');
        } catch (NoImageException $e) {
            self::assertSame(['SAFETY', 'content_policy_violation'], [$e->getContext()['block_reason'] ?? null, $e->getContext()['provider_code'] ?? null]);
        }
    }

    public function testAModeratedEditIsABlockedRequestToo(): void
    {
        $photo = sys_get_temp_dir().'/openai-image-'.bin2hex(random_bytes(4)).'.png';
        file_put_contents($photo, base64_decode(self::PIXEL));
        $refusal = (string) json_encode(['error' => ['message' => 'Rejected.', 'code' => 'moderation_blocked']]);
        $images = new OpenAIImageGeneration($this->api(httpResponses: [new MockResponse($refusal, ['http_code' => 400])]), new NullLogger());

        try {
            $images->generateImage('something moderated', ['model' => 'gpt-image-1', 'images' => [$photo]]);
            self::fail('A moderated edit must throw.');
        } catch (NoImageException $e) {
            self::assertSame('SAFETY', $e->getContext()['block_reason'] ?? null);
        } finally {
            unlink($photo);
        }
    }

    public function testAnyOtherHttpErrorStaysAProviderFailure(): void
    {
        $images = new OpenAIImageGeneration($this->api(curlAnswers: [[(string) json_encode(['error' => ['code' => 'server_error']]), 500, '']]), new NullLogger());

        try {
            $images->generateImage('A bike', ['model' => 'gpt-image-2.5-flare']);
            self::fail('A server error must throw.');
        } catch (ProviderException $e) {
            self::assertNotInstanceOf(NoImageException::class, $e);
            self::assertStringContainsString('HTTP 500', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function gptImageSizes(): iterable
    {
        yield 'nothing asked' => ['gpt-image-2.5', [], '1024x1024'];
        yield 'a default size without a ratio is no request' => ['gpt-image-2.5', ['size' => '1024x1024'], '1024x1024'];
        yield 'auto' => ['gpt-image-2.5', ['size' => 'auto'], 'auto'];
        yield 'standard portrait' => ['gpt-image-1', ['size' => '1024x1536', 'aspect_ratio' => '2:3'], '1024x1536'];
        yield 'free size is kept' => ['gpt-image-2.5', ['size' => '2528x3264', 'aspect_ratio' => '79:102'], '2528x3264'];
        yield 'free size is fitted' => ['gpt-image-2.6-flare', ['size' => '4096x512', 'aspect_ratio' => '8:1'], '2512x848'];
        yield 'older model takes the nearest standard size' => ['gpt-image-1', ['size' => '880x1184', 'aspect_ratio' => '3:4'], '1024x1536'];
        yield 'older model, wide' => ['gpt-image-1.5', ['size' => '1360x768', 'aspect_ratio' => '16:9'], '1536x1024'];
        yield 'a size alone still counts' => ['gpt-image-1', ['size' => '1536x1024'], '1536x1024'];
        yield 'garbage is the default' => ['gpt-image-2.5', ['size' => 'huge'], '1024x1024'];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('gptImageSizes')]
    public function testGptImageGetsASizeItAccepts(string $model, array $options, string $expected): void
    {
        $images = new OpenAIImageGeneration($this->api(curlAnswers: [[(string) json_encode(['data' => [['b64_json' => self::PIXEL]]]), 200, '']]), new NullLogger());

        $images->generateImage('A bike', ['model' => $model] + $options);

        self::assertSame($expected, $this->curlRequests[0]['body']['size']);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function dalleSizes(): iterable
    {
        yield 'nothing asked' => [[], '1024x1024'];
        yield 'auto is not a size it knows' => [['size' => 'auto'], '1024x1024'];
        yield 'portrait' => [['size' => '880x1184', 'aspect_ratio' => '3:4'], '1024x1792'];
        yield 'landscape' => [['size' => '1536x1024', 'aspect_ratio' => '3:2'], '1792x1024'];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('dalleSizes')]
    public function testDallE3GetsOneOfItsThreeSizes(array $options, string $expected): void
    {
        $images = new OpenAIImageGeneration($this->api([OpenAIFixtures::json(CreateResponse::fake(['data' => [['url' => 'https://example.test/a.png', 'revised_prompt' => 'A bike', 'b64_json' => null]]], null, OverrideStrategy::Replace)->toArray())]), new NullLogger());

        $images->generateImage('A bike', $options);

        self::assertSame($expected, $this->sdk->requests()[0]['body']['size']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function olderDalleSizes(): iterable
    {
        yield 'a size is kept' => [['size' => '512x512'], '512x512'];
        yield 'text that is not a size' => [['size' => 'huge'], '1024x1024'];
        yield 'a size with text after it' => [['size' => "512x512\n&n=9"], '1024x1024'];
        yield 'not a string' => [['size' => ['512x512']], '1024x1024'];
        yield 'auto' => [['size' => 'auto'], '1024x1024'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('olderDalleSizes')]
    public function testAnOlderDallEModelNeverGetsTextThatIsNotASize(array $options, string $expected): void
    {
        $images = new OpenAIImageGeneration($this->api([OpenAIFixtures::json(CreateResponse::fake(['data' => [['url' => 'https://example.test/a.png', 'revised_prompt' => 'A bike', 'b64_json' => null]]], null, OverrideStrategy::Replace)->toArray())]), new NullLogger());

        $images->generateImage('A bike', ['model' => 'dall-e-2'] + $options);

        self::assertSame($expected, $this->sdk->requests()[0]['body']['size']);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, ?string}>
     */
    public static function editSizes(): iterable
    {
        yield 'nothing asked keeps the photo\'s orientation' => ['gpt-image-2.5-flare', [], null];
        yield 'the default size without a ratio is no request' => ['gpt-image-2.5-flare', ['size' => '1024x1024'], null];
        yield 'auto is the model\'s choice already' => ['gpt-image-2.5-flare', ['size' => 'auto'], null];
        yield 'a ratio on a model with free sizes' => ['gpt-image-2.5-flare', ['size' => '880x1184', 'aspect_ratio' => '3:4'], '880x1184'];
        yield 'a ratio on a model with fixed sizes' => ['gpt-image-1', ['size' => '880x1184', 'aspect_ratio' => '3:4'], '1024x1536'];
        yield 'square' => ['gpt-image-1.5', ['size' => '1024x1024', 'aspect_ratio' => '1:1'], '1024x1024'];
        yield 'a ratio that is not one' => ['gpt-image-2.5-flare', ['size' => '1024x1024', 'aspect_ratio' => 'wide'], null];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('editSizes')]
    public function testAnEditGetsTheShapeThatWasAskedFor(string $model, array $options, ?string $expected): void
    {
        $photo = sys_get_temp_dir().'/openai-image-'.bin2hex(random_bytes(4)).'.png';
        file_put_contents($photo, base64_decode(self::PIXEL));
        $images = new OpenAIImageGeneration($this->api(httpResponses: [new MockResponse((string) json_encode(['output' => [['type' => 'image_generation_call', 'result' => self::PIXEL]]]))]), new NullLogger());

        try {
            $images->generateImage('Make it upright', ['model' => $model, 'images' => [$photo]] + $options);
        } finally {
            unlink($photo);
        }

        self::assertSame($expected, $this->http->requests()[0]['body']['tools'][0]['size'] ?? null);
    }
}
