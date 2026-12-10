<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Tool\TextToolProtocol;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunReply;
use App\Service\Chat\Loop\ChatRunWrapUp;

/**
 * A reply of the text protocol that could not be read reaches the run as
 * one call of {@see TextToolProtocol::REJECTED}: nothing runs, the model
 * is told the rule once, and a second such reply ends the turn with a
 * plain answer.
 */
final class ChatRunRejectedCallTest extends ChatLoopCase
{
    public function testARejectedReplyRunsNothingAndIsAnsweredWithTheRule(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            self::rejected('there is no tool "drop_tables"'),
            ScriptedChatRunModel::calls('web_search', ['query' => 'synaplan'], 'call_2'),
            ScriptedChatRunModel::says('It adds the Coolify guide.'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame(ChatRunEnd::Answered, $stored->end);
        self::assertSame('It adds the Coolify guide.', $stored->answer);
        self::assertSame(['web_search'], array_column($this->tools->runs, 'name'), 'the rejected call never reached a tool');
        $rule = $model->calls[1]['messages'][3];
        self::assertSame('tool', $rule['role']);
        self::assertSame(TextToolProtocol::REJECTED, $rule['name']);
        self::assertStringStartsWith('Your tool call was not run: there is no tool "drop_tables".', $rule['content']);
    }

    public function testASecondRejectedReplyEndsTheTurnWithAPlainAnswer(): void
    {
        $model = $this->model(new ScriptedChatRunModel(
            self::rejected('the block is not valid JSON'),
            self::rejected('the block is not valid JSON', 'Still trying.'),
            ScriptedChatRunModel::says('Here is what I know without tools.'),
        ));
        $state = $this->open();

        $this->drain();

        $stored = $this->stored($state->runId);
        self::assertSame([], $this->tools->runs);
        self::assertCount(3, $model->calls);
        self::assertSame([], $model->calls[2]['tools'], 'the last call offers no tools');
        self::assertSame(ChatRunEnd::Circling, $stored->end);
        self::assertSame(ChatRunWrapUp::opening(ChatRunEnd::Circling, 'de')."\n\nHere is what I know without tools.", $stored->answer);
        $rules = array_filter($model->calls[2]['messages'], static fn (array $m): bool => TextToolProtocol::REJECTED === ($m['name'] ?? null));
        self::assertCount(1, $rules, 'the rule is said once');
    }

    public function testACallBesideARejectedOneDoesNotRunEither(): void
    {
        $this->model(new ScriptedChatRunModel(
            self::rejected('x'),
            new ChatRunReply('', [
                ['id' => 'call_a', 'name' => 'web_search', 'args' => ['query' => 'x']],
                ['id' => 'call_b', 'name' => TextToolProtocol::REJECTED, 'args' => ['problem' => 'y']],
            ], 1_000),
            ScriptedChatRunModel::says('Plain.'),
        ));
        $this->open();

        $this->drain();

        self::assertSame([], $this->tools->runs);
    }

    private static function rejected(string $problem, string $text = ''): ChatRunReply
    {
        return new ChatRunReply($text, [['id' => 'call_r', 'name' => TextToolProtocol::REJECTED, 'args' => ['problem' => $problem]]], 1_000);
    }
}
