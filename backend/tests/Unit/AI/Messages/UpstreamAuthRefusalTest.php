<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\MessagesUsage;
use App\AI\Messages\UpstreamAuthRefusal;
use PHPUnit\Framework\TestCase;

final class UpstreamAuthRefusalTest extends TestCase
{
    public function testAProvider401BecomesA502ApiError(): void
    {
        $result = UpstreamAuthRefusal::shieldResult([
            'status' => 401,
            'headers' => [],
            'body' => ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'Incorrect API key provided: sk-proj-****abcd']],
            'usage' => new MessagesUsage(),
        ]);

        self::assertSame(502, $result['status']);
        self::assertIsArray($result['body']);
        self::assertSame('api_error', $result['body']['error']['type']);
        self::assertStringNotContainsString('sk-proj', (string) json_encode($result['body']));
    }

    public function testOtherProviderErrorsPassUnchanged(): void
    {
        $body = ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'prompt is too long']];
        $result = UpstreamAuthRefusal::shieldResult(['status' => 400, 'headers' => [], 'body' => $body, 'usage' => new MessagesUsage()]);

        self::assertSame(400, $result['status']);
        self::assertSame($body, $result['body']);
    }

    public function testARefusalFrameInAStreamIsReplaced(): void
    {
        $seen = [];
        $emit = UpstreamAuthRefusal::shieldStream(static function (string|array $frame) use (&$seen): void {
            $seen[] = $frame;
        });

        $emit(['event' => 'error', 'data' => ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]]);
        $emit('{"type":"error","error":{"type":"permission_error","message":"key sk-ant-xyz lacks access"}}');
        $emit("event: content_block_delta\ndata: {\"type\":\"content_block_delta\"}\n\n");
        $emit(['event' => 'message_start', 'data' => ['type' => 'message_start']]);

        self::assertSame(['event' => 'error', 'data' => UpstreamAuthRefusal::body()], $seen[0]);
        self::assertSame(json_encode(UpstreamAuthRefusal::body()), $seen[1]);
        self::assertSame("event: content_block_delta\ndata: {\"type\":\"content_block_delta\"}\n\n", $seen[2]);
        self::assertSame(['event' => 'message_start', 'data' => ['type' => 'message_start']], $seen[3]);
    }
}
