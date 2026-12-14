<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\AI\Messages\GatewayAutoResearch;
use App\AI\Messages\MessagesGateway;
use App\AI\Messages\MessagesTokenCount;
use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\Controller\MessagesApiController;
use App\Entity\User;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The request is gone by the time a streamed turn runs, so the action hands
 * the client's wish for activity events to the turn it starts.
 */
final class MessagesApiControllerActivityTest extends TestCase
{
    #[DataProvider('headers')]
    public function testAStreamedTurnKnowsWhetherTheClientAskedForTheEvents(?string $header, bool $expected): void
    {
        $gateway = $this->createMock(MessagesGateway::class);
        $gateway->method('prepare')->willReturn($this->prepared(stream: true));
        $gateway->expects(self::never())->method('executeComplete');

        $response = $this->controller($gateway)->messages($this->request($header), $this->createStub(User::class));

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertSame($expected, $this->turnOf($response)['activity'] ?? null);
    }

    /**
     * @return iterable<string, array{0: string|null, 1: bool}>
     */
    public static function headers(): iterable
    {
        yield 'a client that says nothing' => [null, false];
        yield 'a client that asks' => ['on', true];
        yield 'a client that declines' => ['off', false];
        yield 'a value that is not the word' => ['yes', false];
    }

    public function testAnAnswerThatIsNotStreamedIsNeverTold(): void
    {
        $gateway = $this->createMock(MessagesGateway::class);
        $gateway->method('prepare')->willReturn($this->prepared(stream: false));
        $gateway->expects(self::never())->method('executeStream');
        $gateway->expects(self::once())
            ->method('executeComplete')
            ->with(self::callback(static fn (array $prepared): bool => !\array_key_exists('activity', $prepared)))
            ->willReturn(['ok' => false, 'status' => 502, 'error_type' => 'api_error', 'message' => 'The provider did not answer.']);

        $response = $this->controller($gateway)->messages($this->request('on'), $this->createStub(User::class));

        self::assertSame(502, $response->getStatusCode());
    }

    private function controller(MessagesGateway $gateway): MessagesApiController
    {
        return new MessagesApiController(
            $gateway,
            $this->createStub(MessagesGatewayConfig::class),
            $this->createStub(HttpClientInterface::class),
            new NullLogger(),
            $this->createStub(GatewayAutoResearch::class),
            $this->createStub(MessagesTokenCount::class),
        );
    }

    private function request(?string $activity): Request
    {
        $request = Request::create('/v1/messages', 'POST', [], [], [], [], (string) json_encode([
            'model' => 'chat-model',
            'max_tokens' => 64,
            'messages' => [['role' => 'user', 'content' => 'Hi']],
        ]));
        if (null !== $activity) {
            $request->headers->set('x-synaplan-activity', $activity);
        }

        return $request;
    }

    /**
     * The prepared turn the stream of this response will run.
     *
     * @return array<string, mixed>
     */
    private function turnOf(StreamedResponse $response): array
    {
        $callback = $response->getCallback();
        self::assertNotNull($callback);
        $turn = (new \ReflectionFunction($callback))->getStaticVariables()['prepared'] ?? null;
        self::assertIsArray($turn);

        return $turn;
    }

    /**
     * @return array<string, mixed>
     */
    private function prepared(bool $stream): array
    {
        return [
            'ok' => true,
            'stream' => $stream,
            'status' => 200,
            'headers' => [],
            'body' => null,
            'raw_stream' => false,
            'usage' => new MessagesUsage(),
            'key_source' => 'operator',
            'resolved' => [
                'provider' => 'anthropic',
                'providerModelId' => 'chat-model',
                'displayModel' => 'chat-model',
                'model_id' => 1,
                'requested' => 'chat-model',
                'aliased_from' => null,
            ],
            'budget' => ['budget' => 0, 'percent' => 0],
            'session_id' => null,
            'session_key' => 'sess',
            'session_client' => 'test',
            'body_mutated' => false,
            'request_body' => [
                'model' => 'chat-model',
                'max_tokens' => 64,
                'messages' => [['role' => 'user', 'content' => 'Hi']],
            ],
            'translator_context' => ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            'tool_loop' => false,
            'tool_catalog' => null,
            'replaced_server_tools' => [],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE,
            'web_fetch' => 'off',
            'vision' => [
                'handling' => 'forward',
                'mode' => 'auto',
                'detail' => 'auto',
                'images_forwarded' => 0,
                'images_omitted' => 0,
            ],
            'context_hash' => null,
            'debug' => false,
        ];
    }
}
