<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Credential\ProviderKeyStore;
use App\AI\Exception\ProviderCancelledException;
use App\AI\Exception\ProviderException;
use App\AI\Interface\VideoGenerationProviderInterface;
use App\AI\Provider\Google\GoogleApiClient;
use App\AI\Provider\Google\GoogleOmniVideo;
use App\AI\Provider\Google\GoogleVideoGeneration;
use App\AI\Provider\HiggsfieldProvider;
use App\AI\Provider\HuggingFaceProvider;
use App\AI\Provider\LooplingProvider;
use App\AI\Provider\XaiProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * While a video renders, the providers set PHP's time limit to some 40 seconds
 * again and again. That limit must not outlive the wait: it would end the
 * process in the middle of the next step of a task.
 */
final class VideoWaitTimeLimitTest extends TestCase
{
    private const DAY = 86400;

    protected function tearDown(): void
    {
        set_time_limit(0);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providers(): iterable
    {
        yield 'Google' => ['google'];
        yield 'xAI' => ['xai'];
        yield 'Higgsfield' => ['higgsfield'];
        yield 'Hugging Face' => ['huggingface'];
        yield 'loopling' => ['loopling'];
    }

    #[DataProvider('providers')]
    public function testTheWaitPutsTheTimeLimitBack(string $name): void
    {
        foreach ([300 => 300, 0 => self::DAY] as $before => $after) {
            set_time_limit($before);
            try {
                $this->provider($name)->generateVideo('A lake', [
                    'model' => 'any-model',
                    'image_url' => 'https://example.com/lake.jpg',
                    'cancel_check' => static fn (): bool => true,
                ]);
                self::fail('A stopped render must end in a cancellation.');
            } catch (ProviderCancelledException) {
            }

            self::assertSame($after, (int) ini_get('max_execution_time'));
        }
    }

    public function testAFinishedVideoPutsTheTimeLimitBackToo(): void
    {
        set_time_limit(300);

        $video = $this->provider('xai')->generateVideo('A lake', ['model' => 'any-model']);

        self::assertSame('https://example.com/lake.mp4', $video[0]['url']);
        self::assertSame(300, (int) ini_get('max_execution_time'));
    }

    public function testTheWaitForAnImagePutsTheTimeLimitBackToo(): void
    {
        set_time_limit(300);
        $provider = $this->provider('higgsfield');
        self::assertInstanceOf(HiggsfieldProvider::class, $provider);

        try {
            $provider->generateImage('A lake', ['model' => 'any-model']);
            self::fail('The faked answer holds no image.');
        } catch (ProviderException) {
        }

        self::assertSame(300, (int) ini_get('max_execution_time'));
    }

    private function provider(string $name): GoogleVideoGeneration|VideoGenerationProviderInterface
    {
        $queue = 'https://queue.example.com/requests/r1';
        $http = new MockHttpClient(static fn (string $method): MockResponse => new MockResponse((string) json_encode('POST' === $method
            ? ['id' => 'r1', 'name' => 'operations/r1', 'status' => 'queued', 'request_id' => 'r1', 'status_url' => $queue.'/status', 'response_url' => $queue]
            : ['status' => 'higgsfield' === $name ? 'failed' : 'done', 'video' => ['url' => 'https://example.com/lake.mp4']])));
        $logger = new NullLogger();
        $google = new GoogleApiClient($http, $logger, 'fake-key', null, null, 'us-central1', null);
        $keys = $this->createStub(ProviderKeyStore::class);
        $keys->method('getKey')->willReturn('fake-key');
        $keys->method('getSecret')->willReturn('fake-secret');

        return match ($name) {
            'google' => new GoogleVideoGeneration($google, $logger, new GoogleOmniVideo($google, $logger)),
            'xai' => new XaiProvider($http, $logger, 'fake-key', pollIntervalSeconds: 0),
            'higgsfield' => new HiggsfieldProvider($http, $logger, $keys, 0),
            'loopling' => new LooplingProvider($http, $logger, 'fake-key', clock: new MockClock()),
            default => new HuggingFaceProvider($http, $logger, 'fake-key'),
        };
    }
}
