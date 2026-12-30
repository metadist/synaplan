<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Credential\ProviderKeyStore;
use App\AI\Exception\ProviderCancelledException;
use App\AI\Exception\ProviderException;
use App\AI\Interface\SupportsAsyncVideo;
use App\AI\Provider\LooplingProvider;
use App\Model\ModelCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The answers have the shape of the ones at https://loopling.ai/developers.
 */
final class LooplingProviderTest extends TestCase
{
    private const API = 'https://loopling.ai/v1';
    private const ID = 'vgen_5f0c1d3e-7a42-4b86-9d15-2c8e6b7a9f31';
    private const FILE_ID = 'file_0f9d2c4b6a8e41739b5d7c1e3a2f4b68';
    private const VIDEO_URL = 'https://media.example.com/v/clip.mp4?sig=s3cret';
    private const JOB_KEY = '3b1f8a6c5d2e49f7a0c4b8d6e1f23579';

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string, redirects: int, seconds: float}> */
    private array $requests = [];
    private string $uploadDir;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-23 09:00:00');
        $this->uploadDir = sys_get_temp_dir().'/loopling_test_'.bin2hex(random_bytes(6));
        mkdir($this->uploadDir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->uploadDir.'/*') ?: []);
        rmdir($this->uploadDir);
        set_time_limit(0);
    }

    // ==================== SUBMIT ====================

    public function testAVideoIsSubmittedUnderTheKeyOfItsJob(): void
    {
        $operation = $this->provider([$this->accepted(['estimated_seconds' => 138, 'deadline_at' => $this->in(1800)])])
            ->startVideoOperation('A lake at dawn', $this->options('happywan', ['duration' => 5, 'aspect_ratio' => '9:16', SupportsAsyncVideo::OPT_JOB_KEY => self::JOB_KEY]));

        self::assertSame(['POST '.self::API.'/video/generations'], $this->calls());
        self::assertSame('Bearer test-key', $this->requests[0]['headers']['authorization']);
        self::assertSame(self::JOB_KEY, $this->requests[0]['headers']['idempotency-key']);
        self::assertSame(0, $this->requests[0]['redirects'], 'A redirect must not carry the request elsewhere.');
        self::assertSame([
            'model' => 'happywan',
            'prompt' => 'A lake at dawn',
            'duration' => 5,
            'resolution' => '720p',
            'metadata' => ['client' => 'synaplan'],
            'aspect_ratio' => '9:16',
        ], $this->sent(0));

        self::assertSame(self::ID, json_decode($operation['operationName'], true)['id']);
        self::assertSame(['happywan', 5, '720p'], [$operation['model'], $operation['duration'], $operation['resolution']]);
        self::assertSame($this->now() + 1860, $operation['deadline_at']);
        self::assertSame(13, $operation['poll_after_seconds'], 'A tenth of the estimate.');
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $expected
     */
    #[DataProvider('lengthsAndResolutions')]
    public function testLengthAndResolutionStayWithinTheCatalogRow(string $model, array $options, array $expected): void
    {
        $this->provider([$this->accepted()])->startVideoOperation('A lake', $this->options($model, $options));

        self::assertSame($expected, array_intersect_key($this->sent(0), $expected));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}>
     */
    public static function lengthsAndResolutions(): iterable
    {
        yield 'a length is always sent' => ['happywan', [], ['duration' => 8, 'resolution' => '720p']];
        yield 'too long' => ['seedance-2.6', ['duration' => 90], ['duration' => 30]];
        yield 'too short' => ['seedance-2.6', ['duration' => 1], ['duration' => 4]];
        yield '4K is written 4k' => ['seedance-2.6', ['resolution' => '4K'], ['resolution' => '4k']];
        yield 'a resolution without a price' => ['seedance-2.6', ['resolution' => '480p'], ['resolution' => '720p']];
    }

    public function testEveryVideoWithoutAJobGetsAKeyOfItsOwn(): void
    {
        $provider = $this->provider([$this->accepted(), $this->accepted()]);
        $provider->startVideoOperation('A lake');
        $provider->startVideoOperation('A lake');

        $keys = array_column(array_column($this->requests, 'headers'), 'idempotency-key');
        self::assertCount(2, array_unique($keys));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $keys[0]);
    }

    /**
     * @param list<\Closure(): MockResponse> $unclear
     */
    #[DataProvider('unclearAnswers')]
    public function testAnUnclearAnswerIsAskedAgainUnderTheSameKey(array $unclear): void
    {
        $operation = $this->provider([...array_map(static fn (\Closure $answer): MockResponse => $answer(), $unclear), $this->accepted()])
            ->startVideoOperation('A lake', [SupportsAsyncVideo::OPT_JOB_KEY => self::JOB_KEY]);

        self::assertStringContainsString(self::ID, $operation['operationName']);
        self::assertCount(\count($unclear) + 1, $this->requests);
        self::assertSame([self::JOB_KEY], array_values(array_unique(array_column(array_column($this->requests, 'headers'), 'idempotency-key'))));
        self::assertCount(1, array_unique(array_column($this->requests, 'body')), 'Another body under the same key is refused.');
    }

    /**
     * @return iterable<string, array{list<\Closure(): MockResponse>}>
     */
    public static function unclearAnswers(): iterable
    {
        yield 'the connection was lost' => [[static fn (): MockResponse => new MockResponse('', ['error' => 'Connection reset by peer'])]];
        yield 'a gateway answered' => [[static fn (): MockResponse => new MockResponse('<html>502 Bad Gateway</html>', ['http_code' => 502])]];
        yield 'internal error, then the first try is not readable yet' => [[
            static fn (): MockResponse => self::refusal(500, 'server_error', 'internal_error', 'Something went wrong on our side. Retry, and quote the request_id if it persists.'),
            static fn (): MockResponse => self::refusal(409, 'invalid_request_error', 'idempotency_conflict', 'This Idempotency-Key is in use by another request; retry it in a moment.'),
        ]];
    }

    public function testAVideoNobodyConfirmedIsNotReportedAsRefused(): void
    {
        $lost = static fn (): MockResponse => new MockResponse('', ['error' => 'Connection timed out']);

        try {
            $this->provider([$lost(), $lost(), $lost()])->startVideoOperation('A lake', [SupportsAsyncVideo::OPT_JOB_KEY => self::JOB_KEY]);
            self::fail('Nothing was accepted.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('may still be rendering, and it may be charged', $e->getMessage());
            self::assertSame(self::JOB_KEY, $e->getContext()['idempotency_key'] ?? null);
        }
    }

    /**
     * An error in loopling's own envelope is final, also with a status a
     * gateway uses.
     */
    #[DataProvider('refusals')]
    public function testARefusalIsFinalAndKeepsItsWords(int $status, string $type, string $code, string $message): void
    {
        try {
            $this->provider([self::refusal($status, $type, $code, $message)])->startVideoOperation('A lake');
            self::fail('The request was refused.');
        } catch (ProviderException $e) {
            self::assertSame('loopling: '.$message, $e->getMessage());
            self::assertSame($status, $e->getCode());
            self::assertSame($code, $e->getContext()['error_code'] ?? null);
        }
        self::assertCount(1, $this->requests);
    }

    /**
     * @return iterable<string, array{int, string, string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'key' => [401, 'authentication_error', 'invalid_api_key', 'Invalid API key.'];
        yield 'balance' => [402, 'insufficient_ink_error', 'insufficient_ink', 'This request needs $0.39 but only $0.10 is available. Add funds at https://loopling.ai/developers/billing and retry.'];
        yield 'too many requests' => [429, 'rate_limit_error', 'rate_limit_exceeded', 'Too many requests. Slow down and retry after the Retry-After delay.'];
        yield 'upstream' => [502, 'provider_error', 'provider_error', 'The provider refused the request.'];
    }

    public function testARejectedPromptReadsAsBlockedContent(): void
    {
        try {
            $this->provider([self::refusal(422, 'invalid_request_error', 'content_rejected', 'The prompt was rejected by the safety check.')])->startVideoOperation('A lake');
            self::fail('The prompt was rejected.');
        } catch (ProviderException $e) {
            self::assertArrayHasKey('block_reason', $e->getContext());
            self::assertStringContainsString('loopling', $e->getMessage());
            self::assertStringNotContainsString('Loopling', $e->getMessage());
        }
        self::assertCount(1, $this->requests);
    }

    // ==================== FIRST FRAME ====================

    public function testALocalFirstFrameIsUploadedAndNamedByItsId(): void
    {
        $this->image('42_beach.png');

        $this->provider([new MockResponse((string) json_encode(['id' => self::FILE_ID, 'object' => 'file']), ['http_code' => 201]), $this->accepted()])
            ->startVideoOperation('The waves move', $this->options('happywan', ['images' => ['42_beach.png'], 'aspect_ratio' => '16:9']));

        self::assertSame(['POST '.self::API.'/files', 'POST '.self::API.'/video/generations'], $this->calls());
        self::assertStringStartsWith('multipart/form-data', $this->requests[0]['headers']['content-type']);
        self::assertStringContainsString('name="file"; filename="frame"', $this->requests[0]['body']);
        self::assertSame((string) strlen($this->requests[0]['body']), $this->requests[0]['headers']['content-length'] ?? null, 'The upload names its length.');
        self::assertStringNotContainsString('42_beach', $this->requests[0]['body']);
        self::assertSame(self::FILE_ID, $this->sent(1)['first_frame_url'] ?? null);
        self::assertArrayNotHasKey('aspect_ratio', $this->sent(1), 'The frame sets the shape.');
    }

    public function testAFirstFrameOnTheWebIsSentAsItsAddress(): void
    {
        $this->provider([$this->accepted()])->startVideoOperation('The waves move', ['image_url' => 'https://example.com/beach.jpg']);

        self::assertCount(1, $this->requests);
        self::assertSame('https://example.com/beach.jpg', $this->sent(0)['first_frame_url'] ?? null);
    }

    #[DataProvider('unusableFrames')]
    public function testAnUnusableFirstFrameStartsNothing(?string $content, int $size, string $message): void
    {
        if (null !== $content) {
            file_put_contents($this->uploadDir.'/frame.png', $content);
            $file = fopen($this->uploadDir.'/frame.png', 'r+');
            self::assertIsResource($file);
            ftruncate($file, max($size, \strlen($content)));
            fclose($file);
        }

        try {
            $this->provider([])->startVideoOperation('The waves move', ['images' => ['frame.png']]);
            self::fail('The first frame cannot be used.');
        } catch (ProviderException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame([], $this->requests);
    }

    /**
     * @return iterable<string, array{?string, int, string}>
     */
    public static function unusableFrames(): iterable
    {
        yield 'missing' => [null, 0, 'was not found'];
        yield 'not an image' => ['just text', 0, 'text/plain'];
        yield 'too large' => ['x', 20 * 1024 * 1024 + 1, 'larger than 20 MiB'];
    }

    public function testAFailedUploadSubmitsNoVideo(): void
    {
        $this->image('beach.png');

        try {
            $this->provider([new MockResponse('<html>', ['http_code' => 503])])->startVideoOperation('The waves move', ['images' => ['beach.png']]);
            self::fail('The first frame was not stored.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('No video was requested', $e->getMessage());
        }
        self::assertSame(['POST '.self::API.'/files'], $this->calls());
    }

    // ==================== POLL ====================

    public function testARunningVideoReportsProgressAndItsLatestDeadline(): void
    {
        $provider = $this->provider([
            $this->generation(['status' => 'queued']),
            $this->generation(['status' => 'running', 'progress' => 40, 'deadline_at' => $this->in(5400)]),
        ]);

        $queued = $provider->pollVideoOperationOnce($this->handle(startedAt: $this->now() - 90));
        self::assertSame([false, 'queued', 50], [$queued['done'], $queued['status'], $queued['percent']], 'Half of the estimate has passed.');
        self::assertArrayNotHasKey('deadline_at', $queued);

        $running = $provider->pollVideoOperationOnce($this->handle());
        self::assertSame([false, 'running', 40], [$running['done'], $running['status'], $running['percent']]);
        self::assertSame($this->now() + 5460, $running['deadline_at'] ?? null);
        self::assertSame(15, $running['poll_after_seconds'] ?? null);
        self::assertSame('GET '.self::API.'/video/generations/'.self::ID, $this->calls()[1]);
    }

    /**
     * @param \Closure(): MockResponse $answer
     */
    #[DataProvider('unansweredPolls')]
    public function testAnUnansweredStatusRequestIsNotAFailure(\Closure $answer): void
    {
        $result = $this->provider([$answer()])->pollVideoOperationOnce($this->handle());

        self::assertSame(['done' => false, 'videoUri' => null, 'error' => null, 'status' => 'running', 'percent' => null], $result);
    }

    /**
     * @return iterable<string, array{\Closure(): MockResponse}>
     */
    public static function unansweredPolls(): iterable
    {
        yield 'lost' => [static fn (): MockResponse => new MockResponse('', ['error' => 'Connection reset by peer'])];
        yield 'a gateway' => [static fn (): MockResponse => new MockResponse('<html>', ['http_code' => 504])];
        yield 'internal error' => [static fn (): MockResponse => self::refusal(500, 'server_error', 'internal_error', 'Something went wrong on our side. Retry, and quote the request_id if it persists.')];
        yield 'too many requests' => [static fn (): MockResponse => self::refusal(429, 'rate_limit_error', 'rate_limit_exceeded', 'Too many requests. Slow down and retry after the Retry-After delay.')];
    }

    public function testARefusedStatusRequestIsAFailure(): void
    {
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('loopling: Invalid API key.');

        $this->provider([self::refusal(401, 'authentication_error', 'invalid_api_key', 'Invalid API key.')])->pollVideoOperationOnce($this->handle());
    }

    public function testAFinishedVideoNamesItsAddressAndWhatItCost(): void
    {
        $result = $this->provider([$this->succeeded()])->pollVideoOperationOnce($this->handle());

        self::assertSame(['done' => true, 'videoUri' => self::VIDEO_URL, 'error' => null, 'status' => 'succeeded', 'percent' => 100, 'provider_cost' => 0.39], $result);
    }

    public function testAFinishedVideoWithoutAnAmountNamesNone(): void
    {
        $result = $this->provider([$this->generation(['status' => 'succeeded', 'video' => ['url' => self::VIDEO_URL]])])->pollVideoOperationOnce($this->handle());

        self::assertArrayNotHasKey('provider_cost', $result, 'An unknown amount must not read as free.');
    }

    #[DataProvider('endsWithoutAVideo')]
    public function testAnEndWithoutAVideoIsTerminal(string $status, ?string $message, string $expected): void
    {
        $error = null !== $message ? ['usd_payg_charged' => 0, 'error' => ['code' => 'provider_failed', 'message' => $message, 'reason' => 'render_failed', 'retryable' => true]] : [];
        $result = $this->provider([$this->generation(['status' => $status] + $error)])->pollVideoOperationOnce($this->handle());

        self::assertSame([true, null, $expected], [$result['done'], $result['videoUri'], $result['error']]);
    }

    /**
     * @return iterable<string, array{string, ?string, string}>
     */
    public static function endsWithoutAVideo(): iterable
    {
        $message = "The provider didn't finish the render. Nothing was charged; retry with a new Idempotency-Key.";
        yield 'failed' => ['failed', $message, 'loopling: '.$message];
        yield 'cancelled' => ['cancelled', null, 'loopling: The video was cancelled.'];
        yield 'a very long message' => ['failed', str_repeat('x', 900), 'loopling: '.str_repeat('x', ProviderException::TEXT_EXCERPT_CHARS)];
    }

    public function testAVideoStoppedByTheSafetyCheckReadsAsBlockedContent(): void
    {
        $provider = $this->provider([$this->generation(['status' => 'failed', 'error' => ['code' => 'content_rejected', 'message' => 'The video was rejected.']])]);

        try {
            $provider->pollVideoOperationOnce($this->handle());
            self::fail('The video was rejected.');
        } catch (ProviderException $e) {
            self::assertArrayHasKey('block_reason', $e->getContext());
        }
    }

    // ==================== WAIT IN THE REQUEST ====================

    public function testAWaitOutlivesStatusRequestsNobodyAnswers(): void
    {
        $missed = static fn (): MockResponse => new MockResponse('', ['error' => 'Connection reset by peer']);
        $seen = [];

        $videos = $this->provider([$this->accepted(), ...array_fill(0, 10, $missed), $this->generation(['status' => 'running', 'progress' => 70]), $this->succeeded()])
            ->generateVideo('A lake', $this->options('happywan', ['duration' => 5, 'progress_callback' => static function (array $progress) use (&$seen): void {
                $seen[] = $progress['percent'];
            }]));

        self::assertSame([['url' => self::VIDEO_URL, 'duration' => 5, 'resolution' => '720p', 'provider_cost' => 0.39]], $videos);
        self::assertSame([70, 100], array_values(array_filter($seen)));
        self::assertCount(1, array_keys($this->calls(), 'POST '.self::API.'/video/generations', true), 'The video is requested once.');
    }

    public function testAWaitEndsAtTheDeadline(): void
    {
        $started = $this->now();
        $running = array_map(fn (): MockResponse => $this->generation(['status' => 'running', 'deadline_at' => $this->in(300)]), range(1, 30));

        try {
            $this->provider([$this->accepted(['deadline_at' => $this->in(300)]), ...$running])->generateVideo('A lake');
            self::fail('The deadline has passed.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
            self::assertSame(self::ID, $e->getContext()['generation_id'] ?? null, 'The video can still be collected.');
        }
        self::assertEqualsWithDelta(360, $this->now() - $started, 15, 'The deadline and a minute.');
    }

    public function testADeadlineThatMovesLaterIsFollowed(): void
    {
        $started = $this->now();
        // Every answer moves the deadline: the video takes 75 minutes.
        $running = array_fill(0, 300, fn (): MockResponse => $this->generation(['status' => 'running', 'deadline_at' => $this->in(600)]));

        $videos = $this->provider([$this->accepted(['deadline_at' => $this->in(600)]), ...$running, $this->succeeded()])->generateVideo('A lake');

        self::assertSame(self::VIDEO_URL, $videos[0]['url']);
        self::assertGreaterThan(3600, $this->now() - $started);
    }

    #[DataProvider('deadlinesBetweenTwoPauses')]
    public function testStatusRequestsStayAWholePauseApartAndNoneStartsAfterTheDeadline(int $movedTo): void
    {
        $started = $this->now();
        // The deadline is 91 seconds and a minute away, a status request is due every 15 seconds.
        // The tenth answer, at 150 seconds, may move the deadline.
        $deadlines = [...array_fill(0, 9, $this->in(91)), ...array_fill(0, 21, $this->in($movedTo))];
        $running = array_map(fn (string $deadline): MockResponse => $this->generation(['status' => 'running', 'deadline_at' => $deadline]), $deadlines);
        $asked = [];
        $provider = $this->provider([$this->accepted(['deadline_at' => $this->in(91)]), ...$running]);

        try {
            $provider->generateVideo('A lake', ['progress_callback' => function () use (&$asked, $started): void {
                $asked[] = $this->now() - $started;
            }]);
            self::fail('The deadline has passed.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('timed out after 150 seconds', $e->getMessage());
        }

        // Not at 151 or 152 as well: a request one second after another is the
        // one the API turns away, and a finished render would count as late.
        self::assertSame([15, 30, 45, 60, 75, 90, 105, 120, 135, 150], $asked);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function deadlinesBetweenTwoPauses(): iterable
    {
        yield 'the deadline stays at 151 seconds' => [91];
        yield 'the last answer moves it to 152 seconds' => [92];
        yield 'the last answer moves it to 164 seconds' => [104];
    }

    public function testNoStatusRequestStartsAfterTheDeadline(): void
    {
        $started = $this->now();
        $running = array_map(fn (): MockResponse => $this->generation(['status' => 'running', 'deadline_at' => $this->in(100)]), range(1, 30));
        $provider = $this->provider([$this->accepted(['deadline_at' => $this->in(100)]), ...$running]);

        try {
            // The deadline is at 160 seconds. The look for a cancellation at 135 comes back 30 seconds late.
            $provider->generateVideo('A lake', ['cancel_check' => function () use ($started): bool {
                if (135 === $this->now() - $started) {
                    $this->clock->sleep(30);
                }

                return false;
            }]);
            self::fail('The deadline has passed.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('timed out after 165 seconds', $e->getMessage());
        }

        // Nine status requests, from 15 to 135 seconds, and none at 165.
        self::assertCount(9, preg_grep('#^GET .*/video/generations/#', $this->calls()));
    }

    public function testEveryRequestToTheApiEndsAfterALimitOfItsOwn(): void
    {
        $this->image('frame.png');
        $provider = $this->provider([
            new MockResponse((string) json_encode(['id' => self::FILE_ID])),
            $this->accepted(),
            $this->generation(['status' => 'running']),
            $this->generation(['status' => 'cancelled']),
        ]);

        $operation = $provider->startVideoOperation('A lake', ['image_url' => 'frame.png']);
        $provider->pollVideoOperationOnce($operation['operationName']);
        $provider->cancelVideoOperation($operation['operationName']);

        // The whole request, not only the pause between two bytes: an answer
        // that never ends must not hold a wait open past its deadline.
        self::assertSame([
            'POST '.self::API.'/files' => 30.0,
            'POST '.self::API.'/video/generations' => 15.0,
            'GET '.self::API.'/video/generations/'.self::ID => 30.0,
            'POST '.self::API.'/video/generations/'.self::ID.'/cancel' => 30.0,
        ], array_combine($this->calls(), array_column($this->requests, 'seconds')));
    }

    public function testADeadlineThatKeepsMovingEndsTheWaitSixHoursAfterTheSubmit(): void
    {
        $started = $this->now();
        // Every answer moves the deadline ten minutes on, and no answer is the last one.
        $running = array_fill(0, 2000, fn (): MockResponse => $this->generation(['status' => 'running', 'deadline_at' => $this->in(600)]));

        try {
            $this->provider([$this->accepted(['deadline_at' => $this->in(600)]), ...$running])->generateVideo('A lake');
            self::fail('Six hours have passed.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
            self::assertSame(self::ID, $e->getContext()['generation_id'] ?? null, 'The video can still be collected.');
        }
        self::assertEqualsWithDelta(SupportsAsyncVideo::MAX_WAIT_SECONDS, $this->now() - $started, 30);
    }

    public function testNoDeadlineIsLaterThanSixHoursAfterTheSubmit(): void
    {
        $startedAt = $this->now();
        $latest = $startedAt + SupportsAsyncVideo::MAX_WAIT_SECONDS;

        $operation = $this->provider([$this->accepted(['deadline_at' => $this->in(86400)])])->startVideoOperation('A lake');
        self::assertSame($latest, $operation['deadline_at']);

        // Five hours later the API names a deadline two hours on.
        $this->clock->sleep(5 * 3600);
        $result = $this->provider([$this->generation(['status' => 'running', 'deadline_at' => $this->in(7200)])])->pollVideoOperationOnce($this->handle($startedAt));
        self::assertSame($latest, $result['deadline_at'] ?? null);
    }

    public function testAStoppedWaitCancelsTheVideo(): void
    {
        try {
            $this->provider([$this->accepted(), $this->generation(['status' => 'cancelled'])])->generateVideo('A lake', ['cancel_check' => static fn (): bool => true]);
            self::fail('A stopped render must end in a cancellation.');
        } catch (ProviderCancelledException) {
        }

        self::assertSame('POST '.self::API.'/video/generations/'.self::ID.'/cancel', $this->calls()[1]);
    }

    // ==================== DOWNLOAD AND KEY ====================

    public function testTheDownloadCarriesNoKey(): void
    {
        self::assertSame('MP4', $this->provider([new MockResponse('MP4')])->downloadVideoRaw(self::VIDEO_URL));
        self::assertSame(['GET '.self::VIDEO_URL], $this->calls());
        self::assertArrayNotHasKey('authorization', $this->requests[0]['headers']);
    }

    public function testADownloadFollowsARedirectOnlyToAnHttpsAddress(): void
    {
        $to = static fn (string $address): MockResponse => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => $address]]);

        self::assertSame('MP4', $this->provider([$to('https://cdn.example.com/clip.mp4?sig=s3cret'), new MockResponse('MP4')])->downloadVideoRaw(self::VIDEO_URL));
        self::assertSame([0, 0], array_column($this->requests, 'redirects'), 'Each redirect is checked before it is followed.');

        $this->requests = [];
        try {
            $this->provider([$to('http://cdn.example.com/clip.mp4?sig=s3cret'), new MockResponse('MP4')])->downloadVideoRaw(self::VIDEO_URL);
            self::fail('The redirect leaves https.');
        } catch (ProviderException $e) {
            self::assertSame('loopling sent the video download to an address that is not https.', $e->getMessage());
        }
        self::assertSame(['GET '.self::VIDEO_URL], $this->calls());
    }

    #[DataProvider('failedDownloads')]
    public function testAFailedDownloadKeepsTheSignedAddressToItself(string $url, ?\Closure $answer): void
    {
        try {
            $this->provider(null !== $answer ? [$answer()] : [])->downloadVideoRaw($url);
            self::fail('Nothing was downloaded.');
        } catch (ProviderException $e) {
            self::assertStringNotContainsString('s3cret', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, ?\Closure(): MockResponse}>
     */
    public static function failedDownloads(): iterable
    {
        yield 'expired' => [self::VIDEO_URL, static fn (): MockResponse => new MockResponse('<Error/>', ['http_code' => 403])];
        yield 'empty' => [self::VIDEO_URL, static fn (): MockResponse => new MockResponse('')];
        yield 'lost' => [self::VIDEO_URL, static fn (): MockResponse => new MockResponse('', ['error' => 'Failed for '.self::VIDEO_URL])];
        yield 'not https' => ['http://media.example.com/v/clip.mp4?sig=s3cret', null];
    }

    public function testTheKeyComesFromTheStoreUnlessOneIsGiven(): void
    {
        $keys = $this->createStub(ProviderKeyStore::class);
        $keys->method('getKey')->willReturn('saved-key');

        $this->provider([$this->accepted()], 'given-key', $keys)->startVideoOperation('A lake');
        $this->provider([$this->accepted()], '', $keys)->startVideoOperation('A lake');

        self::assertSame(['Bearer given-key', 'Bearer saved-key'], array_column(array_column($this->requests, 'headers'), 'authorization'));
    }

    public function testNothingIsSentWithoutAKey(): void
    {
        $provider = $this->provider([], '');
        self::assertFalse($provider->isAvailable());

        try {
            $provider->startVideoOperation('A lake');
            self::fail('There is no key.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('LOOPLING_API_KEY', $e->getMessage().json_encode($e->getContext()));
        }
        self::assertSame([], $this->requests);
    }

    // ==================== HELPERS ====================

    /**
     * @param list<MockResponse|\Closure(): MockResponse> $answers
     */
    private function provider(array $answers, string $key = 'test-key', ?ProviderKeyStore $keyStore = null): LooplingProvider
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $headers = [];
            foreach ($options['headers'] as $line) {
                [$name, $value] = explode(': ', $line, 2) + [1 => ''];
                $headers[strtolower($name)] = $value;
            }
            $body = $options['body'] ?? '';
            if ($body instanceof \Closure) {
                $read = $body;
                for ($body = ''; '' !== $chunk = $read(16372); $body .= $chunk) {
                }
            }
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'redirects' => $options['max_redirects'], 'seconds' => (float) $options['max_duration']];
            $answer = array_shift($answers) ?? throw new TransportException('No answer is prepared for '.$url);

            return $answer instanceof \Closure ? $answer() : $answer;
        });

        return new LooplingProvider($http, new NullLogger(), $key, $this->uploadDir, $keyStore, $this->clock);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function options(string $model, array $options = []): array
    {
        $rows = array_filter(ModelCatalog::all(), static fn (array $row): bool => 'loopling' === $row['service'] && $model === $row['providerId']);

        return ['model' => $model, 'modelConfig' => reset($rows)['json'] ?? null] + $options;
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        return array_map(static fn (array $request): string => $request['method'].' '.$request['url'], $this->requests);
    }

    /**
     * @return array<string, mixed>
     */
    private function sent(int $index): array
    {
        return json_decode($this->requests[$index]['body'], true, flags: \JSON_THROW_ON_ERROR);
    }

    private function handle(?int $startedAt = null): string
    {
        return (string) json_encode(['id' => self::ID, 'duration' => 5, 'resolution' => '720p', 'started_at' => $startedAt ?? $this->now(), 'estimated_seconds' => 180]);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /** A time as the API writes it. */
    private function in(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $this->now() + $seconds);
    }

    private function image(string $name): void
    {
        file_put_contents($this->uploadDir.'/'.$name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function generation(array $fields): MockResponse
    {
        return new MockResponse((string) json_encode($fields + ['id' => self::ID, 'object' => 'video.generation', 'model' => 'happywan', 'created_at' => '2026-12-23T09:00:00.000Z']));
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function accepted(array $fields = []): MockResponse
    {
        return new MockResponse((string) json_encode($fields + ['id' => self::ID, 'object' => 'video.generation', 'status' => 'queued', 'model' => 'happywan', 'usd_payg_reserved' => 0.39]), ['http_code' => 202]);
    }

    private function succeeded(): MockResponse
    {
        return $this->generation([
            'status' => 'succeeded',
            'progress' => 100,
            'usd_payg_charged' => 0.39,
            'video' => ['url' => self::VIDEO_URL, 'content_type' => 'video/mp4', 'duration_seconds' => 5, 'resolution' => '720p', 'aspect_ratio' => '16:9'],
        ]);
    }

    private static function refusal(int $status, string $type, string $code, string $message): MockResponse
    {
        return new MockResponse(
            (string) json_encode(['error' => ['type' => $type, 'code' => $code, 'message' => $message, 'request_id' => '0b7c6f1e-2d4a-4e8b-9c3f-5a1d7e2b8c40']]),
            ['http_code' => $status],
        );
    }
}
