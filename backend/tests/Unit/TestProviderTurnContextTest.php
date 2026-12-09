<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\AI\Provider\TestProvider;
use App\Service\Prompt\TurnContextBlock;
use PHPUnit\Framework\TestCase;

/**
 * The demo provider answers fresh installs and the E2E suite. It reads a
 * chat turn the way a model does: past the turn context in front of the
 * person's words.
 */
final class TestProviderTurnContextTest extends TestCase
{
    public function testACannedReplyDoesNotEchoTheTurnContext(): void
    {
        $turn = TurnContextBlock::prependTo('Tell me about otters', TurnContextBlock::render(["## Current date and time\nNoon, draw nothing."]));

        $reply = (new TestProvider())->chat([
            ['role' => 'system', 'content' => 'You help.'],
            ['role' => 'user', 'content' => $turn],
        ], ['model' => 'test-model']);

        self::assertStringContainsString("canned reply to your message 'tell me about otters'", $reply['content']);
        self::assertStringNotContainsString('turn_context', $reply['content']);
        self::assertStringNotContainsString('picsum', $reply['content'], 'a word in the block does not pick the image reply');
    }

    public function testAToolMarkerAfterTheTurnContextStillCallsTheTool(): void
    {
        $turn = TurnContextBlock::prependTo('TOOLTEST:get_weather:{"city":"Berlin"}', TurnContextBlock::render(['## Time']));

        $reply = (new TestProvider())->chat([['role' => 'user', 'content' => $turn]], [
            'model' => 'test-model',
            'tools' => [['type' => 'function', 'function' => ['name' => 'get_weather', 'parameters' => ['type' => 'object']]]],
        ]);

        self::assertSame('get_weather', $reply['tool_calls'][0]['function']['name'] ?? null);
    }
}
