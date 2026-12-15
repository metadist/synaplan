<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Dropbox;

use App\Entity\Connection;
use App\Service\Dropbox\DropboxClient;
use App\Service\Dropbox\DropboxException;
use App\Service\OAuth\ConnectionAccessTokenProvider;
use App\Tests\Support\UploadReceiver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Same promise as for WebDAV folders: a large file on a slow line arrives, a
 * server that stays silent still ends the upload.
 */
final class DropboxSlowUploadTest extends TestCase
{
    private ?UploadReceiver $receiver = null;

    protected function tearDown(): void
    {
        $this->receiver?->stop();
    }

    public function testAnUploadMayTakeLongerThanTheTimeoutWhileBytesAreMoving(): void
    {
        $stored = $this->client(UploadReceiver::SLOW, 1.0)->upload($this->connection(), str_repeat('x', UploadReceiver::FILE_BYTES), '/Synaplan/film.mp4');

        self::assertSame('/Synaplan/film.mp4', $stored['path']);
    }

    public function testAnUploadThatStopsMovingEndsAfterTheTimeout(): void
    {
        $started = microtime(true);

        try {
            $this->client(UploadReceiver::SILENT, 0.5)->upload($this->connection(), str_repeat('x', UploadReceiver::FILE_BYTES), '/Synaplan/film.mp4');
            self::fail('Expected a DropboxException');
        } catch (DropboxException $e) {
            self::assertStringStartsWith('Could not reach Dropbox', $e->getMessage());
            self::assertLessThan(5.0, microtime(true) - $started);
        }
    }

    /**
     * The address of Dropbox is fixed in the client, so the test sends it to the local receiver.
     */
    private function client(string $behaviour, float $timeoutSeconds): DropboxClient
    {
        $this->receiver = UploadReceiver::start($behaviour);
        $http = new class(HttpClient::create(), $this->receiver->url) implements HttpClientInterface {
            public function __construct(private HttpClientInterface $inner, private string $receiver)
            {
            }

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                return $this->inner->request($method, str_replace('https://content.dropboxapi.com', $this->receiver, $url), $options);
            }

            public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
            {
                return $this->inner->stream($responses, $timeout);
            }

            public function withOptions(array $options): static
            {
                return $this;
            }
        };
        $tokens = $this->createStub(ConnectionAccessTokenProvider::class);
        $tokens->method('accessTokenFor')->willReturn('at-1');

        return new DropboxClient($http, $tokens, new NullLogger(), static function (int $seconds): void {}, $timeoutSeconds);
    }

    private function connection(): Connection
    {
        return new Connection(7, Connection::TYPE_DROPBOX, 'Dropbox');
    }
}
