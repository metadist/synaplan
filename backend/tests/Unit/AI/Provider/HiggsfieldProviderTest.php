<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Credential\ProviderKeyStore;
use App\AI\Exception\ProviderCancelledException;
use App\AI\Exception\ProviderException;
use App\AI\Provider\HiggsfieldProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Unit tests for {@see HiggsfieldProvider}.
 *
 * All HTTP traffic is mocked. The poll interval is set to 0 so the submit ->
 * poll -> parse loop runs without real sleeps.
 */
class HiggsfieldProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        // pollUntilTerminal() re-arms set_time_limit() per iteration (needed
        // under FrankenPHP). In the CLI test runner that call converts the
        // process-wide budget from 0 (unlimited) to 45s of CPU time — and the
        // fatal then fires in whatever unrelated test happens to be running
        // when the whole suite crosses 45s. Restore "unlimited" after each
        // test so this class can never time-bomb the rest of the run.
        set_time_limit(0);
    }

    /**
     * @param array<int, array{status: int, data: array<string, mixed>}>              $responses
     *                                                                                           Ordered HTTP responses (submit first, then each poll)
     * @param list<array{method: string, url: string, options: array<string, mixed>}> $captured
     *                                                                                           Populated with each outgoing request for assertions
     */
    private function makeProvider(
        array $responses,
        array &$captured = [],
        string $platformKey = 'plat-key',
        string $platformSecret = 'plat-secret',
    ): HiggsfieldProvider {
        $mockResponses = array_map(function (array $r): ResponseInterface {
            $response = $this->createMock(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn($r['status']);
            $response->method('toArray')->willReturn($r['data']);

            return $response;
        }, $responses);

        $index = 0;
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('request')->willReturnCallback(
            function (string $method, string $url, array $options = []) use (&$index, $mockResponses, &$captured): ResponseInterface {
                $captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
                $response = $mockResponses[$index] ?? end($mockResponses);
                ++$index;

                return $response;
            }
        );

        $keyStore = $this->createStub(ProviderKeyStore::class);
        $keyStore->method('getKey')->willReturn('' === $platformKey ? null : $platformKey);
        $keyStore->method('getSecret')->willReturn('' === $platformSecret ? null : $platformSecret);

        return new HiggsfieldProvider(
            $httpClient,
            new NullLogger(),
            $keyStore,
            0, // no sleep between polls
        );
    }

    public function testGenerateImageSubmitsThenPollsAndReturnsUrl(): void
    {
        $captured = [];
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => [
                'status' => 'queued',
                'request_id' => 'req-1',
                'status_url' => 'https://platform.higgsfield.ai/requests/req-1/status',
            ]],
            ['status' => 200, 'data' => [
                'status' => 'completed',
                'request_id' => 'req-1',
                'images' => [['url' => 'https://img.example/out.png', 'revised_prompt' => 'a cat, enhanced']],
            ]],
        ], $captured);

        $result = $provider->generateImage('a cat', ['model' => 'higgsfield-ai/soul/standard']);

        self::assertCount(1, $result);
        self::assertSame('https://img.example/out.png', $result[0]['url']);
        self::assertArrayHasKey('b64_json', $result[0]);
        self::assertSame('a cat, enhanced', $result[0]['revised_prompt']);

        // First request must POST to the model endpoint; second must GET the status URL.
        self::assertSame('POST', $captured[0]['method']);
        self::assertSame('https://platform.higgsfield.ai/higgsfield-ai/soul/standard', $captured[0]['url']);
        self::assertSame('GET', $captured[1]['method']);
        self::assertSame('https://platform.higgsfield.ai/requests/req-1/status', $captured[1]['url']);
    }

    /**
     * @return iterable<string, array{array{size?: string, aspect_ratio?: string}, ?string}>
     */
    public static function imageShapes(): iterable
    {
        yield 'nothing asked' => [[], null];
        yield 'auto leaves it to the model' => [['size' => 'auto'], null];
        yield 'a ratio it takes' => [['size' => '880x1184', 'aspect_ratio' => '3:4'], '3:4'];
        yield 'a size becomes the nearest ratio' => [['size' => '2528x3264', 'aspect_ratio' => '79:102'], '3:4'];
        yield 'a ratio it does not take' => [['size' => '1024x1280', 'aspect_ratio' => '4:5'], '3:4'];
        yield 'a very wide one' => [['size' => '4096x512', 'aspect_ratio' => '8:1'], '16:9'];
    }

    /**
     * @param array{size?: string, aspect_ratio?: string} $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('imageShapes')]
    public function testARequestedShapeGoesToTheNearestRatio(array $options, ?string $expected): void
    {
        $captured = [];
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => ['status' => 'queued', 'request_id' => 'req-1', 'status_url' => 'https://platform.higgsfield.ai/requests/req-1/status']],
            ['status' => 200, 'data' => ['status' => 'completed', 'request_id' => 'req-1', 'images' => [['url' => 'https://img.example/out.png']]]],
        ], $captured);

        $provider->generateImage('a cat', ['model' => 'higgsfield-ai/soul/standard'] + $options);

        self::assertSame($expected, $captured[0]['options']['json']['aspect_ratio'] ?? null);
    }

    public function testUsesInlineCredentialsForAuthHeader(): void
    {
        $captured = [];
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => ['status' => 'queued', 'request_id' => 'r', 'status_url' => 'https://platform.higgsfield.ai/requests/r/status']],
            ['status' => 200, 'data' => ['status' => 'completed', 'images' => [['url' => 'https://img/x.png']]]],
        ], $captured);

        $provider->generateImage('hi', [
            'model' => 'higgsfield-ai/soul/standard',
            'credentials' => ['api_key' => 'user-key', 'api_secret' => 'user-secret', 'source' => 'user'],
        ]);

        self::assertSame('Key user-key:user-secret', $captured[0]['options']['headers']['Authorization']);
    }

    public function testFallsBackToPlatformCredentialsWhenNoneSupplied(): void
    {
        $captured = [];
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => ['status' => 'queued', 'request_id' => 'r', 'status_url' => 'https://platform.higgsfield.ai/requests/r/status']],
            ['status' => 200, 'data' => ['status' => 'completed', 'images' => [['url' => 'https://img/x.png']]]],
        ], $captured);

        $provider->generateImage('hi', ['model' => 'higgsfield-ai/soul/standard']);

        self::assertSame('Key plat-key:plat-secret', $captured[0]['options']['headers']['Authorization']);
    }

    public function testThrowsWhenNoCredentialsAvailable(): void
    {
        $captured = [];
        $provider = $this->makeProvider([], $captured, '', '');

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessageMatches('/API key not configured/i');

        $provider->generateImage('hi', ['model' => 'higgsfield-ai/soul/standard']);
    }

    public function testGenerateVideoReturnsVideoUrlWithMetadata(): void
    {
        $captured = [];
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => ['status' => 'queued', 'request_id' => 'v1', 'status_url' => 'https://platform.higgsfield.ai/requests/v1/status']],
            ['status' => 200, 'data' => ['status' => 'in_progress', 'request_id' => 'v1']],
            ['status' => 200, 'data' => ['status' => 'completed', 'request_id' => 'v1', 'video' => ['url' => 'https://vid.example/out.mp4']]],
        ], $captured);

        $result = $provider->generateVideo('a dog runs', [
            'model' => 'higgsfield-ai/dop/standard',
            'image_url' => 'https://img.example/dog.jpg',
            'duration' => 5,
            'resolution' => '1080p',
        ]);

        self::assertCount(1, $result);
        self::assertSame('https://vid.example/out.mp4', $result[0]['url']);
        self::assertSame(5, $result[0]['duration']);
        self::assertSame('1080p', $result[0]['resolution']);

        // image_url must be forwarded in the submit body.
        self::assertSame('https://img.example/dog.jpg', $captured[0]['options']['json']['image_url']);
    }

    public function testNormalizesUnsupportedDurationToSupportedValueForDop(): void
    {
        $captured = [];
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => ['status' => 'queued', 'request_id' => 'v', 'status_url' => 'https://platform.higgsfield.ai/requests/v/status']],
            ['status' => 200, 'data' => ['status' => 'completed', 'request_id' => 'v', 'video' => ['url' => 'https://vid/x.mp4']]],
        ], $captured);

        // 8s is the generic media-handler default but Higgsfield DoP only renders
        // 5s clips — the provider must snap it instead of sending an invalid value.
        $provider->generateVideo('x', [
            'model' => 'higgsfield-ai/dop/standard',
            'image_url' => 'https://img/x.jpg',
            'duration' => 8,
        ]);

        self::assertSame(5, $captured[0]['options']['json']['duration']);
    }

    public function testCancelDuringPollThrowsCancelledAndCallsCancelUrl(): void
    {
        $captured = [];
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => [
                'status' => 'queued',
                'request_id' => 'v',
                'status_url' => 'https://platform.higgsfield.ai/requests/v/status',
                'cancel_url' => 'https://platform.higgsfield.ai/requests/v/cancel',
            ]],
        ], $captured);

        $threw = false;
        try {
            $provider->generateVideo('x', [
                'model' => 'higgsfield-ai/dop/standard',
                'image_url' => 'https://img/x.jpg',
                'cancel_check' => static fn (): bool => true,
            ]);
        } catch (ProviderCancelledException) {
            $threw = true;
        }

        self::assertTrue($threw, 'expected a ProviderCancelledException');
        // submit POST, then a cancel POST to the provider's cancel_url.
        self::assertSame('POST', $captured[0]['method']);
        self::assertSame('POST', $captured[1]['method']);
        self::assertSame('https://platform.higgsfield.ai/requests/v/cancel', $captured[1]['url']);
    }

    public function testAsyncPollAdvancesThePercentWithTheAgeOfTheRender(): void
    {
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => ['status' => 'queued', 'request_id' => 'v', 'status_url' => 'https://platform.higgsfield.ai/requests/v/status']],
            ['status' => 200, 'data' => ['status' => 'in_progress', 'request_id' => 'v']],
        ]);

        $operation = $provider->startVideoOperation('a wave', ['model' => 'higgsfield-ai/dop/standard']);
        self::assertSame(1, $provider->pollVideoOperationOnce($operation['operationName'])['percent']);

        // The same render, submitted 45 of the estimated 90 seconds ago.
        $handle = json_decode($operation['operationName'], true, 512, JSON_THROW_ON_ERROR);
        $startedAt = $handle['started_at'] ?? null;
        $handle['started_at'] = time() - 45;
        $percent = $provider->pollVideoOperationOnce(json_encode($handle, JSON_THROW_ON_ERROR))['percent'];

        self::assertGreaterThanOrEqual(50, $percent);
        self::assertLessThan(60, $percent);
        self::assertEqualsWithDelta(time(), $startedAt, 5, 'The handle carries the time of the submit.');
    }

    public function testAsyncPollReadsAHandleWithoutAStartTime(): void
    {
        $provider = $this->makeProvider([
            ['status' => 200, 'data' => ['status' => 'in_progress', 'request_id' => 'v']],
        ]);

        // A job submitted before the update is still in the queue.
        $result = $provider->pollVideoOperationOnce(json_encode([
            'request_id' => 'v',
            'status_url' => 'https://platform.higgsfield.ai/requests/v/status',
        ], JSON_THROW_ON_ERROR));

        self::assertFalse($result['done']);
        self::assertSame(1, $result['percent']);
    }

    public function testFailedStatusThrows(): void
    {
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => ['status' => 'queued', 'request_id' => 'r', 'status_url' => 'https://platform.higgsfield.ai/requests/r/status']],
            ['status' => 200, 'data' => ['status' => 'failed', 'request_id' => 'r', 'error' => 'model exploded']],
        ]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessageMatches('/model exploded/');

        $provider->generateImage('hi', ['model' => 'higgsfield-ai/soul/standard']);
    }

    public function testNsfwStatusThrowsContentBlocked(): void
    {
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => ['status' => 'queued', 'request_id' => 'r', 'status_url' => 'https://platform.higgsfield.ai/requests/r/status']],
            ['status' => 200, 'data' => ['status' => 'nsfw', 'request_id' => 'r']],
        ]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessageMatches('/blocked/i');

        $provider->generateImage('hi', ['model' => 'higgsfield-ai/soul/standard']);
    }

    public function testSubmitAuthErrorThrows(): void
    {
        $provider = $this->makeProvider([
            ['status' => 401, 'data' => ['error' => 'bad key']],
        ]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessageMatches('/authentication error/i');

        $provider->generateImage('hi', ['model' => 'higgsfield-ai/soul/standard']);
    }

    public function testMissingImagesInCompletedResponseThrows(): void
    {
        $provider = $this->makeProvider([
            ['status' => 202, 'data' => ['status' => 'queued', 'request_id' => 'r', 'status_url' => 'https://platform.higgsfield.ai/requests/r/status']],
            ['status' => 200, 'data' => ['status' => 'completed', 'request_id' => 'r']],
        ]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessageMatches('/no images/i');

        $provider->generateImage('hi', ['model' => 'higgsfield-ai/soul/standard']);
    }

    public function testTheVideoIsDownloadedWithoutCredentialsAndOnlyOverHttps(): void
    {
        $asked = [];
        $answers = [
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://cdn.example.net/clip.mp4']]),
            new MockResponse('MP4BYTES'),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://cdn.example.net/clip.mp4']]),
        ];
        $client = new MockHttpClient(static function (string $method, string $url, array $opts) use (&$asked, &$answers): MockResponse {
            $asked[] = [$url, $opts['max_redirects'], preg_grep('/^authorization:/i', $opts['headers'])];

            return array_shift($answers) ?? new MockResponse('', ['http_code' => 500]);
        });
        $provider = new HiggsfieldProvider($client, new NullLogger(), $this->createStub(ProviderKeyStore::class), 0);

        self::assertSame('MP4BYTES', $provider->downloadVideoRaw('https://cdn.higgsfield.example/clip.mp4'));
        self::assertSame([
            ['https://cdn.higgsfield.example/clip.mp4', 0, []],
            ['https://cdn.example.net/clip.mp4', 0, []],
        ], $asked);

        try {
            $provider->downloadVideoRaw('https://cdn.higgsfield.example/clip.mp4');
            self::fail('The redirect leaves https.');
        } catch (ProviderException $e) {
            self::assertSame('Higgsfield sent the video download to an address that is not https.', $e->getMessage());
            self::assertSame('higgsfield', $e->getProviderName());
        }
        self::assertCount(3, $asked, 'Nothing is asked of the address that is not https.');
    }

    public function testMetadataAndCapabilities(): void
    {
        $provider = $this->makeProvider([]);

        self::assertSame('higgsfield', $provider->getName());
        self::assertSame('Higgsfield', $provider->getDisplayName());
        self::assertContains('image_generation', $provider->getCapabilities());
        self::assertContains('video_generation', $provider->getCapabilities());
        self::assertTrue($provider->isAvailable());
    }

    public function testIsUnavailableWithoutPlatformCredentials(): void
    {
        $captured = [];
        $provider = $this->makeProvider([], $captured, '', '');
        self::assertFalse($provider->isAvailable());
    }
}
