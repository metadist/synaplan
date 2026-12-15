<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Dav;

use App\Service\Dav\DavException;
use App\Service\Dav\DavTarget;
use App\Service\Dav\WebDavClient;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Uploads against a real socket, because the difference between "still
 * sending" and "silent" lies in the HTTP client's own timers. The client's 20
 * seconds are shortened, so a case takes two seconds at most.
 */
final class WebDavSlowUploadTest extends TestCase
{
    /** Larger than what the sockets of both sides hold, so the sender really has to wait. */
    private const FILE_BYTES = 24 * 1024 * 1024;

    /** Takes the first 10 MB in small steps over two seconds, the rest at once, then answers. */
    private const SLOW = <<<'PHP'
        $taken = 0;
        while ($taken < BYTES && !feof($client)) {
            $taken += strlen((string) fread($client, 8192));
            if ($taken < 10 * 1024 * 1024 && $taken > $next) { $next += 100 * 1024; usleep(20000); }
        }
        fwrite($client, "HTTP/1.1 201 Created\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        PHP;

    /** Takes the file at once and says "still working" for a second before it answers. */
    private const WORKING = <<<'PHP'
        $taken = 0;
        while ($taken < BYTES && !feof($client)) { $taken += strlen((string) fread($client, 65536)); }
        for ($i = 0; $i < 5; ++$i) { fwrite($client, "HTTP/1.1 102 Processing\r\n\r\n"); usleep(200000); }
        fwrite($client, "HTTP/1.1 201 Created\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        PHP;

    /** Takes the file and closes the connection before the headers of its answer are complete. */
    private const CUT_ANSWER = <<<'PHP'
        $taken = 0;
        while ($taken < BYTES && !feof($client)) { $taken += strlen((string) fread($client, 65536)); }
        fwrite($client, "HTTP/1.1 201 Created\r\nX-Server: a\r\n");
        PHP;

    /** Accepts the connection and never reads or answers. */
    private const SILENT = 'sleep(30);';

    /** @var resource|null */
    private $server;

    protected function tearDown(): void
    {
        if (null !== $this->server) {
            proc_terminate($this->server, 9);
            proc_close($this->server);
        }
    }

    public function testAnUploadMayTakeLongerThanTheTimeoutWhileBytesAreMoving(): void
    {
        $status = $this->client(1.0)->put($this->target(self::SLOW), 'film.mp4', str_repeat('x', self::FILE_BYTES), 'video/mp4');

        self::assertSame(201, $status);
    }

    public function testAServerThatSaysItIsStillWorkingIsNotSilent(): void
    {
        $status = $this->client(0.6)->put($this->target(self::WORKING), 'film.mp4', str_repeat('x', self::FILE_BYTES), 'video/mp4');

        self::assertSame(201, $status);
    }

    public function testAnAnswerThatBreaksOffEndsTheWait(): void
    {
        $started = microtime(true);

        $status = $this->client(8.0)->put($this->target(self::CUT_ANSWER), 'film.mp4', str_repeat('x', self::FILE_BYTES), 'video/mp4');

        self::assertSame(201, $status);
        self::assertLessThan(5.0, microtime(true) - $started);
    }

    public function testAnUploadThatStopsMovingEndsAfterTheTimeout(): void
    {
        $started = microtime(true);

        try {
            $this->client(0.5)->put($this->target(self::SILENT), 'film.mp4', str_repeat('x', self::FILE_BYTES), 'video/mp4');
            self::fail('Expected a DavException');
        } catch (DavException $e) {
            self::assertSame('127.0.0.1 did not answer in time.', $e->getMessage());
            self::assertLessThan(5.0, microtime(true) - $started);
        }
    }

    public function testAnUploadEndsAtItsLimitEvenWhileBytesAreMoving(): void
    {
        $this->expectException(DavException::class);
        $this->expectExceptionMessage('127.0.0.1 did not answer in time.');

        $this->client(20.0)->put($this->target(self::SLOW), 'film.mp4', str_repeat('x', self::FILE_BYTES), 'video/mp4', [], 1);
    }

    private function client(float $timeoutSeconds): WebDavClient
    {
        return new WebDavClient(HttpClient::create(), new SsrfGuard(), true, 'dev', $timeoutSeconds);
    }

    private function target(string $behaviour): DavTarget
    {
        $code = '$next = 0; $server = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($server, false), "\n"; $client = stream_socket_accept($server, 10);'
            .str_replace('BYTES', (string) self::FILE_BYTES, $behaviour);
        $process = proc_open([\PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->server = $process;

        return new DavTarget('http://'.trim((string) fgets($pipes[1])), 'ada', 'app-password-xyz');
    }
}
