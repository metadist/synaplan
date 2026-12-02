<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Recovery;

use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpArgumentCheck;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Recovery\ToolArgumentRepair;
use App\Service\Multitask\Execution\Recovery\ToolCallRecovery;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ToolCallRecoveryTest extends TestCase
{
    private const SENT = ['aggregations' => [['field' => 'audio.artist', 'metric' => 'sum']]];
    private const CORRECTED = ['aggregations' => [['field' => 'audio.artist', 'subAggregations' => [['field' => 'audio.duration', 'metric' => 'sum']]]]];
    private const ERROR = 'OpenCloud refused the query: metric aggregation needs a numeric field, "audio.artist" is none.';

    /** @var list<array<string, mixed>> arguments of every call the runner made */
    private array $calls = [];

    public function testARefusedCallRunsOnceMoreWithCorrectedArguments(): void
    {
        $repair = $this->createMock(ToolArgumentRepair::class);
        $repair->expects(self::once())->method('correct')->willReturnCallback(
            static function (string $question, array $tool, array $sent, string $problem, ?int $userId): array {
                self::assertSame('Which artist has the longest playing time in OpenCloud?', $question);
                self::assertSame('search', $tool['name']);
                self::assertSame('the live schema', $tool['description'], 'the tool as the server describes it now');
                self::assertSame(self::SENT, $sent);
                self::assertStringContainsString('numeric field', $problem);
                self::assertSame(7, $userId);

                return self::CORRECTED;
            },
        );
        $context = $this->context();
        $retried = 0;

        $result = $this->recovery($repair)->recover($this->runner(NodeResult::ok('Rammstein: 1403840')), $this->node(), $context, $this->refused(), function () use (&$retried): void {
            ++$retried;
        });

        self::assertTrue($result->isSuccessful());
        self::assertSame('Rammstein: 1403840', $result->text);
        self::assertSame([self::CORRECTED], $this->calls);
        self::assertSame(1, $retried);
        self::assertSame(['arguments' => self::CORRECTED], $result->metadata['trace_input']);
        self::assertTrue($result->metadata[ToolCallRecovery::META_CORRECTED]);
        self::assertArrayNotHasKey(ToolCallRecovery::META, $result->metadata);
        self::assertSame(NodeContext::MAX_RECOVERY_PER_TURN - 1, $this->remainingBudget($context));
    }

    public function testASecondRefusalIsTheResultTheAnswerExplains(): void
    {
        $result = $this->recovery($this->repairing())->recover(
            $this->runner(NodeResult::reportableFailure('OpenCloud reported an error: unsupported metric kind "count"')),
            $this->node(),
            $this->context(),
            $this->refused(),
        );

        self::assertTrue($result->isReportableFailure());
        self::assertStringContainsString('unsupported metric kind', (string) $result->error);
        self::assertCount(1, $this->calls, 'one more try, not a loop');
    }

    public function testAnAnswerThatIgnoredFieldsIsAskedAgainButKeptWhenTheSecondTryFails(): void
    {
        $answered = NodeResult::ok('16 matches', [], [ToolCallRecovery::META => [
            'arguments' => ['fieldMetric' => 'sum'],
            'problems' => [['kind' => McpArgumentCheck::UNKNOWN_FIELD, 'text' => 'fieldMetric is not a field of the arguments']],
        ]]);
        $repair = $this->createMock(ToolArgumentRepair::class);
        $repair->expects(self::once())->method('correct')->willReturnCallback(static function (string $question, array $tool, array $sent, string $problem): array {
            self::assertStringContainsString('ignored fields', $problem);
            self::assertStringContainsString('fieldMetric is not a field', $problem);

            return self::CORRECTED;
        });

        $result = $this->recovery($repair)->recover($this->runner(NodeResult::reportableFailure('down')), $this->node(), $this->context(), $answered);

        self::assertTrue($result->isSuccessful());
        self::assertSame('16 matches', $result->text);
        self::assertTrue($result->metadata[ToolCallRecovery::META_CORRECTED], 'a wider search must not follow a correction that was tried');
        self::assertArrayNotHasKey(ToolCallRecovery::META, $result->metadata);
    }

    public function testAFieldTheSystemHasAddedSinceIsNotCorrectedAway(): void
    {
        $answered = NodeResult::ok('Seeed: 3 albums', [], [ToolCallRecovery::META => [
            'arguments' => ['aggregations' => [], 'artist' => 'Seeed'],
            'problems' => [['kind' => McpArgumentCheck::UNKNOWN_FIELD, 'text' => 'artist is not a field of the arguments, its fields are aggregations']],
        ]]);
        $repair = $this->createMock(ToolArgumentRepair::class);
        $repair->expects(self::never())->method('correct');
        $live = ['type' => 'object', 'properties' => ['aggregations' => ['type' => 'array'], 'artist' => ['type' => 'string']], 'additionalProperties' => false];

        $result = $this->recovery($repair, $this->registry(liveSchema: $live))->recover($this->runner(NodeResult::ok('again')), $this->node(), $this->context(), $answered);

        self::assertSame($answered, $result);
        self::assertSame([], $this->calls);
    }

    public function testOnlyAToolTheSystemDeclaresReadOnlyIsCalledAgain(): void
    {
        $repair = $this->createMock(ToolArgumentRepair::class);
        $repair->expects(self::never())->method('correct');
        $runner = $this->runner(NodeResult::ok('again'));

        foreach ([[], ['destructiveHint' => false], ['readOnlyHint' => false]] as $annotations) {
            self::assertSame($this->refused(), $this->recovery($repair, $this->registry(annotations: $annotations))->recover($runner, $this->node(), $this->context(), $this->refused()));
        }
        self::assertSame([], $this->calls);
    }

    public function testACallAPersonApprovedIsNotRunWithOtherArguments(): void
    {
        $repair = $this->createMock(ToolArgumentRepair::class);
        $repair->expects(self::never())->method('correct');
        $context = $this->context();
        $context->grantApproval('n1', 41);

        self::assertSame($this->refused(), $this->recovery($repair)->recover($this->runner(NodeResult::ok('again')), $this->node(), $context, $this->refused()));
        self::assertSame([], $this->calls);
    }

    public function testAReadAWriteUsesKeepsItsArguments(): void
    {
        $repair = $this->createMock(ToolArgumentRepair::class);
        $repair->expects(self::never())->method('correct');
        $plan = TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch', 'depends_on' => [], 'inputs' => ['arguments' => self::SENT], 'params' => ['server_id' => 95, 'tool' => 'search']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => [], 'params' => []],
                ['id' => 'n3', 'capability' => 'mcp_action', 'depends_on' => ['n2'], 'inputs' => ['arguments' => ['path' => '$n2.text']], 'params' => ['server_id' => 95, 'tool' => 'move']],
            ],
        ]);

        $result = $this->recovery($repair)->recover($this->runner(NodeResult::ok('again')), $this->node(), $this->context(), $this->refused(), null, $plan);

        self::assertSame($this->refused(), $result);
        self::assertSame([], $this->calls);
    }

    public function testNothingToCorrectNoBudgetOrNoCorrectionLeavesTheResult(): void
    {
        $repair = $this->createMock(ToolArgumentRepair::class);
        $repair->expects(self::never())->method('correct');
        $recovery = $this->recovery($repair);
        $runner = $this->runner(NodeResult::ok('again'));

        $plain = NodeResult::ok('fine');
        self::assertSame($plain, $recovery->recover($runner, $this->node(), $this->context(), $plain));

        $write = new TaskNode('n1', Capability::McpAction, [], ['arguments' => self::SENT], ['server_id' => 95, 'tool' => 'search']);
        self::assertSame($this->refused(), $recovery->recover($runner, $write, $this->context(), $this->refused()));

        $spent = $this->context();
        for ($i = 0; $i < NodeContext::MAX_RECOVERY_PER_TURN; ++$i) {
            $spent->spendRecovery();
        }
        self::assertSame($this->refused(), $recovery->recover($runner, $this->node(), $spent, $this->refused()));

        $unreported = NodeResult::failed('the tool does not exist', [ToolCallRecovery::META => ['arguments' => self::SENT, 'error' => 'x']]);
        self::assertSame($unreported, $recovery->recover($runner, $this->node(), $this->context(), $unreported));
        self::assertSame([], $this->calls);

        $giving = $this->createMock(ToolArgumentRepair::class);
        $giving->method('correct')->willReturn(null);
        $context = $this->context();
        self::assertSame($this->refused(), $this->recovery($giving)->recover($runner, $this->node(), $context, $this->refused()));
        self::assertSame([], $this->calls);
        self::assertSame(NodeContext::MAX_RECOVERY_PER_TURN, $this->remainingBudget($context), 'no call, no cost');
    }

    public function testTheKeptToolListServesWhenTheServerCannotListItsTools(): void
    {
        $registry = $this->registry(refreshFails: true);
        $repair = $this->createMock(ToolArgumentRepair::class);
        $repair->expects(self::once())->method('correct')->willReturnCallback(static function (string $question, array $tool): array {
            self::assertSame('the kept schema', $tool['description']);

            return self::CORRECTED;
        });

        $result = $this->recovery($repair, $registry)->recover($this->runner(NodeResult::ok('ok')), $this->node(), $this->context(), $this->refused());

        self::assertTrue($result->isSuccessful());
    }

    private function refused(): NodeResult
    {
        static $refused = null;

        return $refused ??= NodeResult::reportableFailure('OpenCloud reported an error: '.self::ERROR, [
            'mcp' => ['server_id' => 95, 'server' => 'OpenCloud', 'tool' => 'search'],
            ToolCallRecovery::META => ['arguments' => self::SENT, 'error' => self::ERROR, 'problems' => []],
        ]);
    }

    private function repairing(): ToolArgumentRepair
    {
        $repair = $this->createMock(ToolArgumentRepair::class);
        $repair->method('correct')->willReturn(self::CORRECTED);

        return $repair;
    }

    private function runner(NodeResult $next): TaskRunner
    {
        $runner = $this->createMock(TaskRunner::class);
        $runner->method('run')->willReturnCallback(function (TaskNode $node) use ($next): NodeResult {
            self::assertSame(['server_id' => 95, 'tool' => 'search'], $node->params);
            $this->calls[] = $node->inputs['arguments'];

            return $next;
        });

        return $runner;
    }

    private function recovery(ToolArgumentRepair $repair, ?McpToolRegistry $registry = null): ToolCallRecovery
    {
        $server = (new McpServerConfig())->setUserId(7)->setName('OpenCloud')->setUrl('http://opencloud-mcp:8090/mcp')->setEnabled(true);
        (new \ReflectionProperty($server, 'id'))->setValue($server, 95);
        $servers = $this->createMock(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturnCallback(static fn (int $id, int $userId): ?McpServerConfig => 95 === $id && 7 === $userId ? $server : null);

        return new ToolCallRecovery($repair, $servers, $registry ?? $this->registry(), new NullLogger());
    }

    /**
     * @param array<string, mixed>|null $liveSchema  the input schema the system lists now
     * @param array<string, mixed>      $annotations the tool's hints
     */
    private function registry(bool $refreshFails = false, ?array $liveSchema = null, array $annotations = ['readOnlyHint' => true]): McpToolRegistry
    {
        $kept = ['type' => 'object', 'properties' => ['aggregations' => ['type' => 'array']], 'additionalProperties' => false];
        $tool = static fn (string $description, array $schema): array => ['name' => 'search', 'description' => $description, 'inputSchema' => $schema, 'annotations' => $annotations];
        $registry = $this->createStub(McpToolRegistry::class);
        if ($refreshFails) {
            $registry->method('refresh')->willThrowException(new McpClientException('unreachable'));
        } else {
            $registry->method('refresh')->willReturn([$tool('the live schema', $liveSchema ?? $kept)]);
        }
        $registry->method('toolsFor')->willReturn([$tool('the kept schema', $kept)]);

        return $registry;
    }

    private function node(): TaskNode
    {
        return new TaskNode('n1', Capability::McpFetch, [], ['arguments' => self::SENT], ['server_id' => 95, 'tool' => 'search']);
    }

    private function context(): NodeContext
    {
        $message = $this->createMock(Message::class);
        $message->method('getText')->willReturn('Which artist has the longest playing time in OpenCloud?');
        $message->method('getUserId')->willReturn(7);

        return new NodeContext($message, [], 7, ['language' => 'en']);
    }

    private function remainingBudget(NodeContext $context): int
    {
        $left = 0;
        while ($context->canSpendRecovery()) {
            $context->spendRecovery();
            ++$left;
        }

        return $left;
    }
}
