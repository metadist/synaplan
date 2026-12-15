<?php

declare(strict_types=1);

namespace App\Service\Http;

use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends a large file without cutting it off while it is still moving.
 *
 * The HTTP client's `timeout` counts only what the server sends, so to it a
 * long upload looks like silence. Here the wait starts again whenever more of
 * the file has left.
 */
final class MovingUpload
{
    /**
     * Returns once the server starts to answer.
     *
     * @param \Closure(array<string, mixed>): ResponseInterface $request       starts the request on $client with these options added
     * @param float                                             $silentSeconds how long the upload may stand still, the `timeout` of the request
     * @param int                                               $maxSeconds    how long it may take in total
     *
     * @throws TransportExceptionInterface
     */
    public static function send(HttpClientInterface $client, \Closure $request, float $silentSeconds, int $maxSeconds): ResponseInterface
    {
        $sent = 0;
        $movedAt = microtime(true);
        $response = $request([
            'max_duration' => $maxSeconds,
            'on_progress' => static function (int $received, int $size, array $info) use (&$sent, &$movedAt): void {
                $now = (int) ($info['size_upload'] ?? 0);
                if ($now > $sent) {
                    $sent = $now;
                    $movedAt = microtime(true);
                }
            },
        ]);
        while (microtime(true) - $movedAt < $silentSeconds) {
            foreach ($client->stream($response, $silentSeconds / 20) as $chunk) {
                if ($chunk->isTimeout()) {
                    continue;
                }
                if ($chunk->isFirst() || $chunk->isLast()) {
                    return $response;
                }
                if (null !== $chunk->getInformationalStatus()) {
                    // "102 Processing": the server is still at work.
                    $movedAt = microtime(true);
                }
            }
        }
        $response->cancel();

        throw new TimeoutException('The upload stopped moving.');
    }
}
