<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\Service\Exception\StreamCancelledException;
use App\Service\Http\ConnectionHeartbeat;
use App\Service\Http\HeartbeatHttpClient;
use App\Tests\Support\UploadReceiver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ConnectionHeartbeatTest extends TestCase
{
    /** Reads the request, says nothing for three seconds, as a model that thinks, and then answers. */
    private const THINKS = <<<'PHP'
        fread($client, 8192);
        sleep(3);
        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 4\r\nConnection: close\r\n\r\ndone");
        PHP;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-29 09:00:00');
    }

    public function testARequestBeatsWhileTheOtherSideIsSilent(): void
    {
        $server = UploadReceiver::start(self::THINKS);
        $heartbeat = new ConnectionHeartbeat(new NativeClock(), new NullLogger());
        $client = new HeartbeatHttpClient(HttpClient::create(), $heartbeat);
        $beats = 0;
        try {
            $answer = $heartbeat->during(static function () use (&$beats): bool {
                ++$beats;

                return true;
            }, 1, 60, static fn (): string => $client->request('GET', $server->url)->getContent());
        } finally {
            $server->stop();
        }

        self::assertSame('done', $answer);
        self::assertGreaterThanOrEqual(2, $beats, 'no byte arrived for three seconds');
    }

    public function testItBeatsOncePerInterval(): void
    {
        $beats = 0;
        $this->stream(static function () use (&$beats): bool {
            ++$beats;

            return true;
        }, chunks: 60, secondsApart: 5);

        self::assertSame(10, $beats, 'every 30 seconds of the five minutes, not with every chunk');
    }

    public function testAFailingBeatNeitherEndsTheRequestNorTheHeartbeat(): void
    {
        $beats = 0;
        $body = $this->stream(static function () use (&$beats): bool {
            if (1 === ++$beats) {
                throw new \RuntimeException('no answer');
            }

            return true;
        }, chunks: 6, secondsApart: 30);

        self::assertSame('......', $body);
        self::assertSame(6, $beats);
    }

    public function testItStopsOnceThereIsNothingLeftToKeep(): void
    {
        $beats = 0;
        $body = $this->stream(static function () use (&$beats): bool {
            ++$beats;

            return false;
        }, chunks: 6, secondsApart: 30);

        self::assertSame('......', $body);
        self::assertSame(1, $beats);
    }

    public function testARequestThatNeverFinishesHasALimit(): void
    {
        $limits = [];
        $heartbeat = new ConnectionHeartbeat($this->clock, new NullLogger());
        $client = new HeartbeatHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$limits): MockResponse {
            $limits[] = (float) ($options['max_duration'] ?? 0);

            return new MockResponse('ok');
        }), $heartbeat);

        $heartbeat->during(static fn (): bool => true, 30, 1_800, static function () use ($client): void {
            $client->request('GET', 'https://model.test')->getContent();
            $client->request('GET', 'https://model.test', ['max_duration' => 20])->getContent();
            $client->request('GET', 'https://model.test', ['max_duration' => 9_000])->getContent();
        });
        $client->request('GET', 'https://model.test')->getContent();

        self::assertSame([1_800.0, 20.0, 1_800.0, 0.0], $limits, 'outside a unit a request is left as it is');
    }

    public function testTheCallersOwnProgressIsStillCalled(): void
    {
        $seen = 0;
        $own = static function (int $now, int $size, array $info) use (&$seen): void {
            ++$seen;
        };
        $heartbeat = new ConnectionHeartbeat($this->clock, new NullLogger());
        $client = new HeartbeatHttpClient(new MockHttpClient(new MockResponse('ok')), $heartbeat);

        $heartbeat->during(static fn (): bool => true, 30, 60, static fn (): string => $client->request('GET', 'https://model.test', ['on_progress' => $own])->getContent());

        self::assertGreaterThan(0, $seen);
    }

    public function testWorkInsideOtherWorkLeavesTheOuterHeartbeatAsItWas(): void
    {
        $beats = [];
        $beat = static function (string $which) use (&$beats): \Closure {
            return static function () use (&$beats, $which): bool {
                $beats[] = $which;

                return true;
            };
        };
        $heartbeat = new ConnectionHeartbeat($this->clock, new NullLogger());

        $heartbeat->during($beat('outer'), 30, 60, function () use ($heartbeat, $beat): void {
            $heartbeat->during($beat('inner'), 5, 60, function () use ($heartbeat): void {
                $this->clock->sleep(5);
                $heartbeat->tick();
            });
            $this->clock->sleep(25);
            $heartbeat->tick();
        });

        self::assertSame(['inner', 'outer'], $beats);
    }

    public function testAfterAStopNoFurtherRequestIsSent(): void
    {
        $sent = 0;
        $silence = function (): \Generator {
            $this->clock->sleep(1);
            yield '.';
        };
        $heartbeat = new ConnectionHeartbeat($this->clock, new NullLogger());
        $client = new HeartbeatHttpClient(new MockHttpClient(static function () use (&$sent, $silence): MockResponse {
            ++$sent;

            return new MockResponse($silence());
        }), $heartbeat);

        try {
            $heartbeat->stoppable(static fn (): bool => true, static function () use ($client): string {
                try {
                    return $client->request('GET', 'https://model.test')->getContent();
                } catch (\Throwable) {
                    // A provider's own second try.
                    return $client->request('GET', 'https://model.test')->getContent();
                }
            });
            self::fail('The Stop must end the work.');
        } catch (StreamCancelledException) {
        }

        self::assertSame(1, $sent);
        self::assertNull($heartbeat->stop(), 'the next call starts without it');
    }

    /** @param \Closure(): bool $beat */
    private function stream(\Closure $beat, int $chunks, int $secondsApart): string
    {
        $heartbeat = new ConnectionHeartbeat($this->clock, new NullLogger());
        $body = function () use ($chunks, $secondsApart): \Generator {
            for ($i = 0; $i < $chunks; ++$i) {
                $this->clock->sleep($secondsApart);
                yield '.';
            }
        };
        $client = new HeartbeatHttpClient(new MockHttpClient(new MockResponse($body())), $heartbeat);

        return $heartbeat->during($beat, 30, 1_800, static fn (): string => $client->request('GET', 'https://model.test')->getContent());
    }
}
