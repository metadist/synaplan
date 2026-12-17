<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatToolResult;
use App\Service\Tool\Execution\ToolLimits;

/**
 * A web result sized for its room reaches the model whole; every other tool
 * result is still cut at {@see ToolLimits::RESULT_CHARS}.
 */
final class ChatRunWebTextTest extends ChatLoopCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A 200k-token window: two results of 50k characters stay far below the fold.
        $this->window = 200_000;
    }

    public function testAWebResultWithinItsRoomReachesTheNextCallWhole(): void
    {
        $page = str_repeat('The guide says it word for word. ', 1_500);
        $this->tools->played['web_search'] = static fn (): ChatToolResult => ChatToolResult::text($page)->within(80_000);
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'guide']),
            ScriptedChatRunModel::says('Done.'),
        ));
        $this->open();

        $this->drain();

        self::assertGreaterThan(ToolLimits::RESULT_CHARS, mb_strlen($page));
        self::assertSame($page, $this->toolMessage($model->calls[1]['messages'], 'call_1'));
    }

    public function testAWebResultAboveItsRoomIsCutAtTheRoom(): void
    {
        $page = str_repeat('A', 30_000);
        $this->tools->played['web_search'] = static fn (): ChatToolResult => ChatToolResult::text($page)->within(20_000);
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'guide']),
            ScriptedChatRunModel::says('Done.'),
        ));
        $this->open();

        $this->drain();

        self::assertSame(20_001, mb_strlen($this->toolMessage($model->calls[1]['messages'], 'call_1')));
    }

    public function testAnotherToolsLongResultIsStillClamped(): void
    {
        $this->tools->played['custom:order'] = static fn (): ChatToolResult => ChatToolResult::text(str_repeat('B', 50_000));
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('custom:order'),
            ScriptedChatRunModel::says('Done.'),
        ));
        $this->open();

        $this->drain();

        self::assertSame(ToolLimits::RESULT_CHARS + 1, mb_strlen($this->toolMessage($model->calls[1]['messages'], 'call_1')));
    }

    /** The same search again is answered from the transcript, still whole. */
    public function testARepeatedWebReadKeepsItsWholeResult(): void
    {
        $page = str_repeat('The guide says it word for word. ', 1_500);
        $this->tools->played['web_search'] = static fn (): ChatToolResult => ChatToolResult::text($page)->within(80_000);
        $model = $this->model(new ScriptedChatRunModel(
            ScriptedChatRunModel::calls('web_search', ['query' => 'guide']),
            new ChatRunReply('', [['id' => 'call_2', 'name' => 'web_search', 'args' => ['query' => 'guide']]], 1_000),
            ScriptedChatRunModel::says('Done.'),
        ));
        $this->open();

        $this->drain();

        self::assertCount(1, $this->tools->runs, 'the second read came from the transcript');
        self::assertSame($page, $this->toolMessage($model->calls[2]['messages'], 'call_2'));
    }

    /**
     * @param list<array<string, mixed>> $messages
     */
    private function toolMessage(array $messages, string $id): string
    {
        foreach ($messages as $message) {
            if ('tool' === ($message['role'] ?? null) && $id === ($message['tool_call_id'] ?? null)) {
                return (string) $message['content'];
            }
        }
        self::fail('no tool message '.$id);
    }
}
