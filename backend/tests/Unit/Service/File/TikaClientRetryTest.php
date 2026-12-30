<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\TikaClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * An upload waits for Tika. A file Tika refused or could not finish in time
 * gets the same answer on the next try, so those are not tried again.
 */
final class TikaClientRetryTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir().'/tika-retry-'.bin2hex(random_bytes(4)).'.pdf';
        file_put_contents($this->file, '%PDF-1.4 test');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testAFileTikaRefusesIsNotSentAgain(): void
    {
        [$text, $meta, $requests] = $this->extract([
            new MockResponse('', ['http_code' => 200]),
            new MockResponse('encrypted document', ['http_code' => 422]),
            new MockResponse('never reached', ['http_code' => 200]),
        ]);

        self::assertNull($text);
        self::assertSame(1, $meta['attempts']);
        self::assertSame(2, $requests);
    }

    public function testAFileTikaCannotFinishInTimeIsNotSentAgain(): void
    {
        [$text, $meta, $requests] = $this->extract([
            new MockResponse('', ['http_code' => 200]),
            // An empty chunk is how the mock client says "no data before the timeout".
            new MockResponse((static function (): \Generator {
                yield '';
            })()),
            new MockResponse('never reached', ['http_code' => 200]),
        ]);

        self::assertNull($text);
        self::assertSame(1, $meta['attempts']);
        self::assertSame(2, $requests);
    }

    public function testAServerErrorIsTriedAgain(): void
    {
        [$text, $meta, $requests] = $this->extract([
            new MockResponse('', ['http_code' => 200]),
            new MockResponse('restarting', ['http_code' => 503]),
            new MockResponse('The text of the document', ['http_code' => 200]),
        ]);

        self::assertSame('The text of the document', $text);
        self::assertSame(2, $meta['attempts']);
        self::assertSame(3, $requests);
    }

    /** A damaged file stays damaged; a server that restarts, or that does not let Synaplan in, says nothing about the file. */
    public function testOnlyAnAnswerAboutTheFileIsARefusal(): void
    {
        $refused = function (int $status): bool {
            [, $meta] = $this->extract([new MockResponse('', ['http_code' => 200]), ...array_fill(0, 3, new MockResponse('', ['http_code' => $status]))]);

            return $meta['refused'];
        };

        self::assertSame([true, true], [$refused(422), $refused(415)]);
        self::assertSame([false, false, false, false], [$refused(401), $refused(429), $refused(500), $refused(503)]);

        file_put_contents($this->file, '');
        [, $meta] = $this->extract([new MockResponse('', ['http_code' => 200])]);
        self::assertTrue($meta['refused'], 'An empty file was taken for an outage.');

        unlink($this->file);
        [, $meta] = $this->extract([new MockResponse('', ['http_code' => 200])]);
        self::assertFalse($meta['refused'], 'A storage that is away was taken for an answer about the file.');
    }

    /**
     * @param list<MockResponse> $responses the health check first, then one per extraction attempt
     *
     * @return array{0: string|null, 1: array<string, mixed>, 2: int} text, meta, requests made
     */
    private function extract(array $responses): array
    {
        $http = new MockHttpClient($responses);
        $client = new TikaClient($http, new NullLogger(), 'http://tika.test:9998', 1000, 2, 0, null, null);

        [$text, $meta] = $client->extractText($this->file, 'application/pdf');

        return [$text, $meta, $http->getRequestsCount()];
    }
}
