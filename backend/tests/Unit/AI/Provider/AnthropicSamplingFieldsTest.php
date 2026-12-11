<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Provider\AnthropicProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AnthropicSamplingFieldsTest extends TestCase
{
    public function testStopSequencesAndTheHashedUserReachTheMessagesBody(): void
    {
        $body = $this->sentBody([
            'model' => 'claude-sonnet-5',
            'stop' => ['END'],
            'seed' => 7,
            'presence_penalty' => 0.5,
            'end_user' => 'syn-abc',
        ]);

        self::assertSame(['END'], $body['stop_sequences']);
        self::assertSame(['user_id' => 'syn-abc'], $body['metadata']);
        self::assertArrayNotHasKey('seed', $body);
        self::assertArrayNotHasKey('presence_penalty', $body);
    }

    public function testABodyWithoutTheFieldsStaysAsItWas(): void
    {
        $body = $this->sentBody(['model' => 'claude-sonnet-5']);

        self::assertArrayNotHasKey('stop_sequences', $body);
        self::assertArrayNotHasKey('metadata', $body);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function sentBody(array $options): array
    {
        $seen = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $request) use (&$seen): MockResponse {
            $seen = json_decode((string) $request['body'], true);

            return new MockResponse((string) json_encode([
                'id' => 'msg_1',
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'text', 'text' => 'OK']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 3, 'output_tokens' => 1],
            ]), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
        });

        (new AnthropicProvider($client, new NullLogger(), 'sk-ant-test-fake'))->chat([['role' => 'user', 'content' => 'Hi']], $options);
        self::assertIsArray($seen);

        return $seen;
    }
}
