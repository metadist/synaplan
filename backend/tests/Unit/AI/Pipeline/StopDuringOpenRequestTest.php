<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Pipeline;

use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCapability;
use App\AI\Stream\UsageAtStop;
use App\Service\Exception\StreamCancelledException;
use App\Service\Http\ConnectionHeartbeat;
use App\Service\Http\HeartbeatHttpClient;
use App\Tests\Support\UploadReceiver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/** A Stop pressed while the provider is silent comes out of the call as a Stop, whichever client read the answer. */
final class StopDuringOpenRequestTest extends TestCase
{
    /** One word, a note that it had time to arrive, then nothing for half a minute. */
    private const FALLS_SILENT = <<<'PHP'
        fread($client, 8192);
        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n");
        fwrite($client, 'data: {"id":"1","object":"chat.completion.chunk","created":1,"model":"m","choices":[{"index":0,"delta":{"role":"assistant","content":"Hello"},"finish_reason":null}]}'."\n\n");
        usleep(200000);
        touch(ARRIVED);
        sleep(30);
        PHP;

    private ConnectionHeartbeat $requests;

    protected function setUp(): void
    {
        $this->requests = new ConnectionHeartbeat(new NativeClock(), new NullLogger());
    }

    /** The OpenAI client reads the answer through a PHP stream, which only says that it broke. */
    public function testAStopIsNotLostInTheOpenAiClient(): void
    {
        $heard = [];
        $began = microtime(true);

        try {
            $this->stream(static function (HeartbeatHttpClient $http, string $url, callable $onChunk): void {
                $client = \OpenAI::factory()->withApiKey('test')->withBaseUri($url)->withHttpClient(new Psr18Client($http))->make();
                foreach ($client->chat()->createStreamed(['model' => 'm', 'messages' => [['role' => 'user', 'content' => 'Hi']]]) as $chunk) {
                    $onChunk($chunk->choices[0]->delta->content);
                }
            }, static function (mixed $chunk) use (&$heard): void {
                $heard[] = $chunk;
            });
            self::fail('The Stop must end the call.');
        } catch (StreamCancelledException) {
        }

        self::assertSame(['Hello'], $heard);
        self::assertLessThan(15, microtime(true) - $began);
    }

    public function testTheCountsReadSoFarGoWithAStopTheClientWrapped(): void
    {
        $stop = new StreamCancelledException('stopped');
        try {
            UsageAtStop::carriedOutOf(static fn (): never => throw new \RuntimeException('transport', 0, $stop), static fn (): array => ['prompt_tokens' => 9_000]);
        } catch (\RuntimeException $e) {
            self::assertSame('transport', $e->getMessage());
        }

        self::assertSame(['prompt_tokens' => 9_000], $stop->carriedUsage());
    }

    /** The provider returned after all: its own counts win over an estimate. */
    public function testAStopThatMeetsACompleteAnswerCarriesItsCounts(): void
    {
        $clock = new MockClock('2026-12-29 09:00:00');
        $requests = new ConnectionHeartbeat($clock, new NullLogger());

        try {
            $requests->stoppable(static fn (): bool => true, static fn (): mixed => (new AiCallPipeline(requests: $requests))->stream(self::call(), static function () use ($clock, $requests): array {
                $clock->sleep(1);
                try {
                    $requests->endIfStopped();
                } catch (StreamCancelledException) {
                    // Lost on the way.
                }

                return ['usage' => ['prompt_tokens' => 9_000, 'completion_tokens' => 70, 'provider_cost' => 0.0123, 'model' => 'm']];
            }, static function (): void {
            }));
            self::fail('The Stop must end the call.');
        } catch (StreamCancelledException $stop) {
            self::assertSame(['prompt_tokens' => 9_000, 'completion_tokens' => 70, 'provider_cost' => 0.0123], $stop->carriedUsage());
        }
    }

    /**
     * Stop is pressed once the word has arrived. Pressed from the start, it
     * could end the request first: the heartbeat asks whenever a second turns over.
     *
     * @param \Closure(HeartbeatHttpClient, string, callable(mixed): void): void $transport
     * @param \Closure(mixed): void                                              $onChunk
     */
    private function stream(\Closure $transport, \Closure $onChunk): void
    {
        $arrived = sys_get_temp_dir().'/stop-test-'.bin2hex(random_bytes(8));
        $server = UploadReceiver::start(str_replace('ARRIVED', var_export($arrived, true), self::FALLS_SILENT));
        $http = new HeartbeatHttpClient(HttpClient::create(), $this->requests);
        // In production PHP only logs the warning of a stream that broke.
        set_error_handler(static fn (): bool => true, \E_USER_WARNING | \E_WARNING);
        try {
            $this->requests->stoppable(static fn (): bool => is_file($arrived), fn (): mixed => (new AiCallPipeline(requests: $this->requests))->stream(
                self::call(),
                static function (AiCall $call, callable $on) use ($transport, $http, $server): array {
                    $transport($http, $server->url, $on);

                    return [];
                },
                $onChunk,
            ));
        } finally {
            restore_error_handler();
            $server->stop();
            @unlink($arrived);
        }
    }

    private static function call(): AiCall
    {
        return new AiCall(
            capability: AiCapability::ChatStream,
            provider: 'openai',
            model: 'm',
            context: new AiCallContext(userId: 7, source: AiCallSource::ChatWeb),
            payload: AiCallPayload::chat([['role' => 'user', 'content' => 'Hi']]),
            options: new AiCallOptions(),
        );
    }
}
