<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Plan;

use App\Service\Multitask\Plan\RawReadReply;
use App\Service\Multitask\Plan\TaskPlanValidator;
use PHPUnit\Framework\TestCase;

final class RawReadReplyTest extends TestCase
{
    private const REQUEST = "What's in my OpenCloud home folder?";

    public function testAReplyThatCopiesARawReadGetsAnAnswerStep(): void
    {
        $adjusted = (new RawReadReply())->adjust($this->plan("\$n1.text\nWhich of these is your personal space?"), self::REQUEST, null, 'general');

        self::assertSame(['n1', 'n3', 'n2'], array_column($adjusted['tasks'], 'id'));
        $answer = $adjusted['tasks'][1];
        self::assertSame('chat', $answer['capability']);
        self::assertSame(['n1'], $answer['depends_on']);
        self::assertStringStartsWith(self::REQUEST, $answer['inputs']['text']);
        self::assertStringContainsString("\$n1.text\nWhich of these is your personal space?", $answer['inputs']['text']);
        self::assertSame('$n3.text', $adjusted['tasks'][2]['inputs']['text']);
        self::assertSame(['n1', 'n3'], $adjusted['tasks'][2]['depends_on']);
        self::assertSame('n2', $adjusted['reply_node']);
        self::assertSame([], (new TaskPlanValidator())->validate($adjusted));
    }

    public function testAReadThatIsTheReplyGetsAnAnswerAndKeepsItsFiles(): void
    {
        $adjusted = (new RawReadReply())->adjust($this->readReply(), self::REQUEST, null, 'general');

        self::assertSame(['n1', 'n2', 'n3'], array_column($adjusted['tasks'], 'id'));
        self::assertSame('chat', $adjusted['tasks'][1]['capability']);
        self::assertSame(['n1'], $adjusted['tasks'][1]['depends_on']);
        self::assertStringEndsWith('$n1.text', $adjusted['tasks'][1]['inputs']['text']);
        self::assertSame([
            'id' => 'n3',
            'capability' => 'compose_reply',
            'depends_on' => ['n1', 'n2'],
            'inputs' => ['text' => '$n2.text', 'attachments' => ['$n1.files']],
        ], $adjusted['tasks'][2]);
        self::assertSame('n3', $adjusted['reply_node']);
        self::assertSame([], (new TaskPlanValidator())->validate($adjusted));
    }

    public function testWithoutComposeReplyTheAnswerOfAReadIsTheReply(): void
    {
        $adjusted = (new RawReadReply())->adjust($this->readReply(), self::REQUEST, ['mcp_fetch', 'chat'], 'general');

        self::assertSame(['n1', 'n2'], array_column($adjusted['tasks'], 'id'));
        self::assertSame('n2', $adjusted['reply_node']);
    }

    public function testTheAnswerTakesTheRequestsTopic(): void
    {
        $fromRead = (new RawReadReply())->adjust($this->readReply(), self::REQUEST, null, 'project-assistant');
        $fromCompose = (new RawReadReply())->adjust($this->plan('$n1.text'), self::REQUEST, null, 'project-assistant');
        $noTopic = (new RawReadReply())->adjust($this->plan('$n1.text'), self::REQUEST, null, ' ');

        self::assertSame(['topic_id' => 'project-assistant'], $fromRead['tasks'][1]['params']);
        self::assertSame(['topic_id' => 'project-assistant'], $fromCompose['tasks'][1]['params']);
        self::assertSame(['topic_id' => 'general'], $noTopic['tasks'][1]['params']);
    }

    public function testEveryTextFieldSpellingAndBraceCountsAsACopy(): void
    {
        foreach (['${n1.text}', '$n1.result', 'Here: $n1.results'] as $text) {
            $adjusted = (new RawReadReply())->adjust($this->plan($text), self::REQUEST, null, 'general');

            self::assertCount(3, $adjusted['tasks'], $text);
        }
    }

    public function testAMailboxSearchIsAReadThatGetsAnAnswer(): void
    {
        $request = 'Was hat mir der Steuerberater letzte Woche geschrieben?';
        $search = ['id' => 'n1', 'capability' => 'email_search', 'params' => ['query' => 'Steuerberater', 'since' => '2026-12-10']];
        $copied = [
            'version' => 1,
            'language' => 'de',
            'reply_node' => 'n2',
            'tasks' => [$search, ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']]],
        ];
        $direct = ['version' => 1, 'language' => 'de', 'reply_node' => 'n1', 'tasks' => [$search]];

        $fromCompose = (new RawReadReply())->adjust($copied, $request, null, 'general');
        $fromRead = (new RawReadReply())->adjust($direct, $request, null, 'general');

        self::assertSame(['n1', 'n3', 'n2'], array_column($fromCompose['tasks'], 'id'));
        self::assertSame('chat', $fromCompose['tasks'][1]['capability']);
        self::assertSame(['n1'], $fromCompose['tasks'][1]['depends_on']);
        self::assertStringStartsWith($request, $fromCompose['tasks'][1]['inputs']['text']);
        self::assertSame('$n3.text', $fromCompose['tasks'][2]['inputs']['text']);
        self::assertSame('n2', $fromCompose['reply_node']);
        self::assertSame(['n1', 'n2', 'n3'], array_column($fromRead['tasks'], 'id'));
        self::assertSame('chat', $fromRead['tasks'][1]['capability']);
        self::assertSame('$n2.text', $fromRead['tasks'][2]['inputs']['text']);
        self::assertSame('n3', $fromRead['reply_node']);
        self::assertSame([], (new TaskPlanValidator())->validate($fromCompose));
        self::assertSame([], (new TaskPlanValidator())->validate($fromRead));
    }

    public function testAReplyThatCopiesAWrittenAnswerStaysAsItIs(): void
    {
        $plan = [
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch', 'inputs' => ['arguments' => []], 'params' => ['server_id' => 95, 'tool' => 'list_spaces']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => 'List the spaces: $n1.text'], 'params' => ['topic_id' => 'general']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n2'], 'inputs' => ['text' => '$n2.text']],
            ],
        ];

        self::assertSame($plan, (new RawReadReply())->adjust($plan, self::REQUEST, null, 'general'));
        $plan['tasks'][2]['inputs']['text'] = "\$n1.text\n\n\$n2.text";
        self::assertSame($plan, (new RawReadReply())->adjust($plan, self::REQUEST, null, 'general'));
    }

    public function testNoChangeWithoutACopyAReplyOtherThanComposeOrChatOff(): void
    {
        $attachmentsOnly = $this->plan('Here are your files.');
        $chatReply = $this->plan('$n1.text');
        $chatReply['tasks'][1]['capability'] = 'chat';

        self::assertSame($attachmentsOnly, (new RawReadReply())->adjust($attachmentsOnly, self::REQUEST, null, 'general'));
        self::assertSame($chatReply, (new RawReadReply())->adjust($chatReply, self::REQUEST, null, 'general'));
        self::assertSame($this->plan('$n1.text'), (new RawReadReply())->adjust($this->plan('$n1.text'), self::REQUEST, ['mcp_fetch', 'compose_reply'], 'general'));
    }

    /**
     * @return array<string, mixed>
     */
    private function readReply(): array
    {
        return [
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n1',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch', 'inputs' => ['arguments' => []], 'params' => ['server_id' => 95, 'tool' => 'list_folder']],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(string $replyText): array
    {
        return [
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch', 'inputs' => ['arguments' => []], 'params' => ['server_id' => 95, 'tool' => 'list_spaces']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['text' => $replyText]],
            ],
        ];
    }
}
