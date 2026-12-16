<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * A local HTTP server in its own process that receives one upload. A mock
 * client cannot show how a slow connection behaves, a real socket can.
 */
final class UploadReceiver
{
    /** Larger than what the sockets of both sides hold, so the sender really has to wait. */
    public const FILE_BYTES = 24 * 1024 * 1024;

    /** Takes the first 10 MB in small steps over two seconds, the rest at once, then answers. */
    public const SLOW = <<<'PHP'
        $taken = 0;
        while ($taken < BYTES && !feof($client)) {
            $taken += strlen((string) fread($client, 8192));
            if ($taken < 10 * 1024 * 1024 && $taken > $next) { $next += 100 * 1024; usleep(20000); }
        }
        fwrite($client, "HTTP/1.1 201 Created\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        PHP;

    /** Takes the file at once and says "still working" for a second before it answers. */
    public const WORKING = <<<'PHP'
        $taken = 0;
        while ($taken < BYTES && !feof($client)) { $taken += strlen((string) fread($client, 65536)); }
        for ($i = 0; $i < 5; ++$i) { fwrite($client, "HTTP/1.1 102 Processing\r\n\r\n"); usleep(200000); }
        fwrite($client, "HTTP/1.1 201 Created\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        PHP;

    /** Accepts the connection and never reads or answers. */
    public const SILENT = 'sleep(30);';

    /**
     * @param resource $process
     */
    private function __construct(
        public readonly string $url,
        private $process,
    ) {
    }

    public static function start(string $behaviour): self
    {
        $code = '$next = 0; $server = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($server, false), "\n"; $client = stream_socket_accept($server, 10);'
            .str_replace('BYTES', (string) self::FILE_BYTES, $behaviour);
        $process = proc_open([\PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('The upload receiver did not start.');
        }

        return new self('http://'.trim((string) fgets($pipes[1])), $process);
    }

    public function stop(): void
    {
        proc_terminate($this->process, 9);
        proc_close($this->process);
    }
}
