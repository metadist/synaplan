<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Plan;

use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\InvalidTaskPlanException;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaskPlanTest extends TestCase
{
    public function testSingleChatPlanIsDegenerate(): void
    {
        $plan = TaskPlan::singleChatPlan('de');

        self::assertTrue($plan->isSingleNode());
        self::assertSame('de', $plan->language);
        self::assertSame('n1', $plan->replyNode);
        self::assertSame(Capability::Chat, $plan->nodes[0]->capability);
    }

    public function testSingleChatPlanCarriesCustomTopic(): void
    {
        // Migration carrier: a custom user topic keeps its prompt id so the
        // PromptMeta.aiModel pin survives downstream.
        $plan = TaskPlan::singleChatPlan('en', topicId: 'legal-review', promptId: 'legal-review');

        self::assertSame('legal-review', $plan->nodes[0]->params['topic_id']);
        self::assertSame('legal-review', $plan->nodes[0]->params['prompt_id']);
    }

    /**
     * A description of a file that the plan brings along never reaches a step.
     * Each of these steps stores, sends or reads the files in its inputs.
     */
    #[DataProvider('stepsThatUseFiles')]
    public function testAPlanNamesAFileOnlyByReference(string $capability, string $key): void
    {
        $written = ['path' => '/api/v1/files/uploads/a.png', 'local_path' => 'a.png', 'type' => 'image'];
        $node = $this->node($capability, [
            $key => [$written, '$n1.file', [$written], ['local_path' => '$n1.text'], ['path' => ['path' => 'b.png']]],
            'single' => $written,
            'text' => 'The path is a.png',
        ]);

        // The emptied entries stay: a step must not take them for "no file was named".
        self::assertSame([
            $key => [['type' => 'image'], '$n1.file', [['type' => 'image']], [], []],
            'single' => ['type' => 'image'],
            'text' => 'The path is a.png',
        ], $node->inputs);
    }

    public function testAReferenceWrappedInAnEntryStillHandsOverTheFile(): void
    {
        $inputs = ['file' => ['path' => '$n1.file'], 'files' => [['local_path' => '$message.files'], ['path' => '$n1.files']]];

        self::assertSame($inputs, $this->node('file_analysis', $inputs)->inputs);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stepsThatUseFiles(): iterable
    {
        yield 'the answer' => ['compose_reply', 'attachments'];
        yield 'a folder' => ['save_to_folder', 'files'];
        yield 'an email' => ['email_me', 'attachments'];
        yield 'reading a file' => ['file_analysis', 'files'];
        yield 'changing a picture' => ['image_generation', 'image'];
        yield 'merging documents' => ['document_combine', 'files'];
    }

    public function testAPathInTheArgumentsForAnotherSystemStays(): void
    {
        $arguments = ['path' => 'notes/today.md', 'options' => ['path' => 'x']];

        foreach (['mcp_fetch', 'mcp_action', 'tool_call', 'outbound_webhook', 'condition'] as $capability) {
            self::assertSame(['arguments' => $arguments], $this->node($capability, ['arguments' => $arguments])->inputs, $capability);
        }
    }

    public function testAPlanCannotBringTheResultOfAResearchStep(): void
    {
        $node = $this->node('research', [], ['question' => 'When?', 'research_report' => 'Now.', 'research_files' => [['path' => 'a.md']], 'research_failed' => 'No.']);

        self::assertSame(['question' => 'When?'], $node->params);
    }

    /**
     * @param array<string, mixed> $inputs
     * @param array<string, mixed> $params
     */
    private function node(string $capability, array $inputs, array $params = []): TaskNode
    {
        return TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'chat'],
                ['id' => 'n2', 'capability' => $capability, 'depends_on' => ['n1'], 'inputs' => $inputs, 'params' => $params],
            ],
        ])->nodes[1];
    }

    public function testFromArrayBuildsNodes(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text'],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1'], 'params' => ['style' => 'short']],
            ],
        ]);

        self::assertCount(2, $plan->nodes);
        self::assertSame('n2', $plan->replyNode);
        self::assertSame(Capability::ExtractText, $plan->nodeById('n1')?->capability);
        self::assertSame('short', $plan->nodeById('n2')?->params['style']);
    }

    public function testFromArrayThrowsOnInvalid(): void
    {
        $this->expectException(InvalidTaskPlanException::class);

        TaskPlan::fromArray([
            'version' => 1,
            'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => 'nope']],
        ]);
    }

    public function testTopologicalOrderRespectsDependencies(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n4',
            'tasks' => [
                ['id' => 'n4', 'capability' => 'compose_reply', 'depends_on' => ['n2', 'n3']],
                ['id' => 'n3', 'capability' => 'text2sound', 'depends_on' => ['n2']],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1']],
                ['id' => 'n1', 'capability' => 'extract_text'],
            ],
        ]);

        $order = array_map(static fn ($n) => $n->id, $plan->topologicalOrder());

        // Each node must appear after all of its dependencies.
        self::assertLessThan(array_search('n2', $order, true), array_search('n1', $order, true));
        self::assertLessThan(array_search('n3', $order, true), array_search('n2', $order, true));
        self::assertLessThan(array_search('n4', $order, true), array_search('n3', $order, true));
        self::assertSame('n4', end($order));
    }

    public function testRoundTripThroughArray(): void
    {
        $payload = [
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n1',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'chat', 'depends_on' => [], 'inputs' => [], 'params' => []],
            ],
        ];

        $plan = TaskPlan::fromArray($payload);

        self::assertSame($payload, $plan->toArray());
    }
}
