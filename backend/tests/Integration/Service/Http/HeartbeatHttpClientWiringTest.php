<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Http;

use App\AI\Pipeline\AiCallPipeline;
use App\AI\Service\AiFacade;
use App\Service\Http\ConnectionHeartbeat;
use App\Tests\Support\UploadReceiver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Every model provider sends through the container's `http_client`. A request
 * on it has to reach the heartbeat, or a long model call loses its unit again.
 */
final class HeartbeatHttpClientWiringTest extends KernelTestCase
{
    public function testARequestOfTheSharedClientBeats(): void
    {
        $client = static::getContainer()->get('http_client');
        self::assertInstanceOf(HttpClientInterface::class, $client);
        $heartbeat = static::getContainer()->get(ConnectionHeartbeat::class);
        self::assertInstanceOf(ConnectionHeartbeat::class, $heartbeat);
        $server = UploadReceiver::start('fread($client, 8192); fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: close\r\n\r\ndone");');
        $beats = 0;
        try {
            $answer = $heartbeat->during(static function () use (&$beats): bool {
                ++$beats;

                return true;
            }, 0, 60, static fn (): string => $client->request('GET', $server->url)->getContent());
        } finally {
            $server->stop();
        }

        self::assertSame('done', $answer);
        self::assertGreaterThan(0, $beats);
    }

    /** Without it a Stop that a client library loses would count as a failure of the provider, unbilled. */
    public function testThePipelineOfTheFacadeAsksTheSameHeartbeatForAStop(): void
    {
        $heartbeat = static::getContainer()->get(ConnectionHeartbeat::class);
        self::assertInstanceOf(ConnectionHeartbeat::class, $heartbeat);
        $facade = static::getContainer()->get(AiFacade::class);
        self::assertInstanceOf(AiFacade::class, $facade);

        self::assertSame($heartbeat, new \ReflectionProperty(AiCallPipeline::class, 'requests')->getValue($facade->pipeline()));
    }
}
