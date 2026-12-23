<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Message;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\StepOutput;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\SavedTask\Graph\StepInputResolver;
use PHPUnit\Framework\TestCase;

/** What a step hands to later steps is the same before and after a pause, however often the run pauses. */
final class StepOutputTest extends TestCase
{
    private const FIELDS = ['subject' => ['from' => 'n1', 'field' => 'ticket.id'], 'body' => ['from' => 'n1'], 'attached' => ['from' => 'n1', 'field' => 'files']];

    public function testALaterStepGetsTheTextTheFilesAndTheMappedFieldOfAnEarlierOne(): void
    {
        $files = [['path' => 'a.pdf', 'type' => 'pdf'], ['path' => 'b.pdf', 'type' => 'pdf']];
        $before = NodeResult::ok('Ticket created', $files, ['ticket' => ['id' => 'T-7', 'url' => 'https://example.org/T-7'], 'debug' => 'not needed later']);

        // The card of a tool step has neither a text nor a second file.
        $after = $before;
        foreach (range(1, 2) as $pause) {
            $stored = json_decode((string) json_encode(StepOutput::of($this->plan(), 'n1', $after)), true);
            $after = StepOutput::restore(NodeResult::ok(null, [['path' => 'a.pdf', 'type' => 'pdf']]), $stored);
        }

        self::assertSame(['subject' => 'T-7', 'body' => 'Ticket created', 'attached' => $files], $this->resolved($after));
        self::assertSame($this->resolved($before), $this->resolved($after));
        self::assertSame(['ticket' => ['id' => 'T-7']], $after->metadata, 'only what a later step takes is kept');
    }

    public function testAFailureTheChatCanShowStaysOne(): void
    {
        $failure = NodeResult::explainedFailure('This skill is switched off.');

        $after = StepOutput::restore(NodeResult::failed('This skill is switched off.'), StepOutput::of($this->plan(), 'n1', $failure));

        self::assertEquals($failure->metadata, $after->metadata);
    }

    public function testOnlyARunThatWaitsKeepsTheOutputOfItsSteps(): void
    {
        $context = new NodeContext($this->createStub(Message::class), [], 7, []);
        $context->setResult('n1', NodeResult::ok('Ticket created'));
        $cards = ['n1' => ['query' => 'create']];
        self::assertSame($cards, StepOutput::addTo($cards, $this->plan(), $context));

        $context->setResult('n2', NodeResult::waitingApproval(4));

        self::assertSame(
            ['n1' => ['query' => 'create', 'output' => ['text' => 'Ticket created']], 'n2' => ['output' => []]],
            StepOutput::addTo($cards, $this->plan(), $context),
        );
    }

    private function plan(): TaskPlan
    {
        return TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => 'n2', 'tasks' => [
            ['id' => 'n1', 'capability' => 'tool_call', 'params' => ['tool' => 'custom:crm']],
            ['id' => 'n2', 'capability' => 'tool_call', 'depends_on' => ['n1'], 'params' => ['tool' => 'custom:mail', 'inputs' => self::FIELDS]],
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolved(NodeResult $result): array
    {
        $context = new NodeContext($this->createStub(Message::class), [], 7, []);
        $context->setResult('n1', $result);

        return (new StepInputResolver())->resolveAll(self::FIELDS, $context);
    }
}
