<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Exception\ProviderException;
use App\AI\Provider\FinishedVideoDownload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FinishedVideoDownloadTest extends TestCase
{
    private const URL = 'https://media.example.com/v/clip.mp4?sig=s3cret';
    private const ELSEWHERE = 'https://cdn.example.net/files/clip.mp4?token=s3cret';
    private const LIMIT_SECONDS = 120;
    private const LIMIT_BYTES = 1024 * 1024;
    private const TOO_LARGE = 'loopling video download failed: the video is larger than 1 MiB';
    private const TOO_SLOW = 'loopling video download failed: the video did not arrive in time';

    /** @var list<array{url: string, headers: list<string>, redirects: int, seconds: float, idle: float, kept: mixed}> */
    private array $requests = [];
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-30 09:00:00');
    }

    public function testTheVideoIsReadWithoutAKeyAndRedirectsAreNotLeftToTheClient(): void
    {
        self::assertSame('MP4', $this->fetch([new MockResponse('MP4')]));

        self::assertSame([self::URL], array_column($this->requests, 'url'));
        self::assertSame(0, $this->requests[0]['redirects']);
        self::assertSame([], preg_grep('/^(authorization|cookie):/i', $this->requests[0]['headers']));
        self::assertSame([120.0, 120.0], [$this->requests[0]['seconds'], $this->requests[0]['idle']]);
    }

    public function testTheClientIsAskedByNameToKeepTheVideo(): void
    {
        $this->fetch([new MockResponse('MP4', ['response_headers' => ['Content-Type' => 'video/mp4']])]);

        // The video is handed over as one string at the end. Left to itself the
        // client keeps only text, JSON and XML, and nothing would be there.
        self::assertTrue($this->requests[0]['kept']);
    }

    #[DataProvider('redirects')]
    public function testARedirectToAnHttpsAddressIsFollowed(string $location, string $expected): void
    {
        self::assertSame('MP4', $this->fetch([self::redirect($location), new MockResponse('MP4')]));

        self::assertSame([self::URL, $expected], array_column($this->requests, 'url'));
        self::assertSame(0, $this->requests[1]['redirects']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function redirects(): iterable
    {
        yield 'another host' => [self::ELSEWHERE, self::ELSEWHERE];
        yield 'a path on the same host' => ['/files/clip.mp4', 'https://media.example.com/files/clip.mp4'];
        yield 'a host without a scheme' => ['//cdn.example.net/clip.mp4', 'https://cdn.example.net/clip.mp4'];
        yield 'the scheme in capitals' => ['HTTPS://cdn.example.net/clip.mp4', 'https://cdn.example.net/clip.mp4'];
        yield 'only a new signature: the same file' => ['?sig=n3w', 'https://media.example.com/v/clip.mp4?sig=n3w'];
        yield 'only a fragment: the same file' => ['#t=10', self::URL];
    }

    #[DataProvider('addressesThatAreNotHttps')]
    public function testARedirectToAnAddressThatIsNotHttpsIsRefused(string $location): void
    {
        $message = $this->failure([self::redirect($location), new MockResponse('SECRET')]);

        self::assertSame('loopling sent the video download to an address that is not https.', $message);
        self::assertCount(1, $this->requests, 'Nothing is asked of the address the redirect names.');
    }

    #[DataProvider('addressesThatAreNotHttps')]
    public function testAFirstAddressThatIsNotHttpsIsRefused(string $url): void
    {
        $message = $this->failure([new MockResponse('SECRET')], $url);

        self::assertSame('loopling returned a video address that is not https.', $message);
        self::assertSame([], $this->requests);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function addressesThatAreNotHttps(): iterable
    {
        yield 'http' => ['http://media.example.com/v/clip.mp4?sig=s3cret'];
        yield 'a metadata service' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'a file' => ['file:///etc/passwd'];
        yield 'ftp' => ['ftp://media.example.com/clip.mp4'];
        yield 'https without slashes' => ['https:media.example.com/clip.mp4'];
    }

    public function testADownloadEndsAfterFiveRedirects(): void
    {
        $message = $this->failure(array_fill(0, 10, static fn (): MockResponse => self::redirect(self::ELSEWHERE)));

        self::assertSame('loopling video download failed: more than 5 redirects', $message);
        self::assertCount(6, $this->requests);
    }

    #[DataProvider('answersWithoutAVideo')]
    public function testAnAnswerWithoutAVideoIsAFailure(\Closure $answer, string $expected): void
    {
        self::assertSame('loopling video download failed: '.$expected, $this->failure([$answer()]));
    }

    /**
     * @return iterable<string, array{\Closure(): MockResponse, string}>
     */
    public static function answersWithoutAVideo(): iterable
    {
        yield 'expired' => [static fn (): MockResponse => new MockResponse('<Error/>', ['http_code' => 403]), 'HTTP 403'];
        yield 'gone' => [static fn (): MockResponse => new MockResponse('', ['http_code' => 404]), 'HTTP 404'];
        yield 'a redirect that names no address' => [static fn (): MockResponse => new MockResponse('', ['http_code' => 302]), 'HTTP 302'];
        yield 'part of a file' => [static fn (): MockResponse => new MockResponse('MP', ['http_code' => 206]), 'HTTP 206'];
        yield 'empty' => [static fn (): MockResponse => new MockResponse(''), 'the answer was empty'];
        yield 'lost' => [static fn (): MockResponse => new MockResponse('', ['error' => 'Failed for '.self::URL]), TransportException::class];
        yield 'lost on the way' => [static fn (): MockResponse => new MockResponse(['MP', new TransportException('Reset for '.self::URL)]), TransportException::class];
        yield 'nothing for too long' => [static fn (): MockResponse => new MockResponse(['MP', '', '4']), 'the video did not arrive in time'];
    }

    public function testAVideoAtTheSizeLimitIsRead(): void
    {
        $half = str_repeat('a', intdiv(self::LIMIT_BYTES, 2));

        self::assertSame($half.$half, $this->fetch([new MockResponse([$half, $half], ['response_headers' => ['Content-Length' => (string) self::LIMIT_BYTES]])]));
    }

    public function testAVideoThatSaysItIsOverTheSizeLimitIsRefused(): void
    {
        $body = str_repeat('a', self::LIMIT_BYTES + 1);

        self::assertSame(self::TOO_LARGE, $this->failure([new MockResponse($body, ['response_headers' => ['Content-Length' => (string) \strlen($body)]])]));
    }

    public function testAVideoThatGrowsOverTheSizeLimitIsRefused(): void
    {
        // No length is named, so the limit is found while the video arrives.
        $half = str_repeat('a', intdiv(self::LIMIT_BYTES, 2));

        self::assertSame(self::TOO_LARGE, $this->failure([new MockResponse([$half, $half, 'a'])]));
    }

    public function testTheSizeLimitIsTheOneTheDocsName(): void
    {
        self::assertSame(256 * 1024 * 1024, FinishedVideoDownload::MAX_BYTES, 'docs/CONFIGURATION.md says 256 MiB.');
    }

    public function testTheTimeLimitIsForTheWholeDownloadRedirectsIncluded(): void
    {
        // Every answer takes 50 seconds to arrive.
        $slow = fn (): MockResponse => $this->after(50, self::redirect(self::ELSEWHERE));

        $message = $this->failure([$slow, $slow, $slow, new MockResponse('MP4')]);

        self::assertSame(self::TOO_SLOW, $message);
        self::assertSame([120.0, 70.0, 20.0], array_column($this->requests, 'seconds'));
        self::assertSame([120.0, 70.0, 20.0], array_column($this->requests, 'idle'));
    }

    public function testAVideoThatArrivesTooSlowlyIsStopped(): void
    {
        $body = (function (): \Generator {
            yield 'MP';
            $this->clock->sleep(self::LIMIT_SECONDS + 1);
            yield '4';
        })();

        self::assertSame(self::TOO_SLOW, $this->failure([new MockResponse($body)]));
    }

    public function testAConnectionTheClientEndsAtTheTimeLimitReadsAsTooSlow(): void
    {
        $ended = fn (): MockResponse => $this->after(self::LIMIT_SECONDS, new MockResponse('', ['error' => 'Operation timed out for '.self::URL]));

        self::assertSame(self::TOO_SLOW, $this->failure([$ended]));
    }

    public function testTheFailureNamesItsProvider(): void
    {
        try {
            (new FinishedVideoDownload(new MockHttpClient(new MockResponse('', ['http_code' => 403]))))->fetch(self::URL, 'higgsfield', 'Higgsfield', self::LIMIT_SECONDS);
            self::fail('Nothing was downloaded.');
        } catch (ProviderException $e) {
            self::assertSame('Higgsfield video download failed: HTTP 403', $e->getMessage());
            self::assertSame('higgsfield', $e->getProviderName());
        }
    }

    // ==================== HELPERS ====================

    /**
     * @param list<MockResponse|\Closure(): MockResponse> $answers
     */
    private function fetch(array $answers, string $url = self::URL): string
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            self::assertSame('GET', $method);
            $this->requests[] = [
                'url' => $url,
                'headers' => $options['headers'],
                'redirects' => $options['max_redirects'],
                'seconds' => (float) $options['max_duration'],
                'idle' => (float) $options['timeout'],
                'kept' => $options['buffer'],
            ];
            $answer = array_shift($answers) ?? throw new TransportException('No answer is prepared for '.$url);

            return $answer instanceof \Closure ? $answer() : $answer;
        });

        return (new FinishedVideoDownload($http, $this->clock, self::LIMIT_BYTES))->fetch($url, 'loopling', 'loopling', self::LIMIT_SECONDS);
    }

    /**
     * The message of the failure. It never holds an address: a signed link is
     * a credential for the video.
     *
     * @param list<MockResponse|\Closure(): MockResponse> $answers
     */
    private function failure(array $answers, string $url = self::URL): string
    {
        try {
            $this->fetch($answers, $url);
        } catch (ProviderException $e) {
            self::assertStringNotContainsString('s3cret', $e->getMessage());
            self::assertStringNotContainsString('example', $e->getMessage());
            self::assertNull($e->getPrevious(), 'The cause would carry the address into the log.');

            return $e->getMessage();
        }

        self::fail('Nothing was to be downloaded.');
    }

    private static function redirect(string $location): MockResponse
    {
        return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => $location]]);
    }

    private function after(int $seconds, MockResponse $answer): MockResponse
    {
        $this->clock->sleep($seconds);

        return $answer;
    }
}
