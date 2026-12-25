<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\AI\Messages\MessagesTranslatorInterface;
use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Tools\AnalyzeImageTool;
use App\AI\Messages\Tools\GatewayOwnedDeps;
use App\AI\Messages\Tools\GatewayRunPayer;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\AI\Messages\Tools\GatewayToolLoop;
use App\AI\Messages\Tools\NativeToolRegistry;
use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\DTO\CostResult;
use App\Entity\McpServerConfig;
use App\Entity\User;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpClient;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The Messages gateway writes its usage row after the whole tool loop, so the
 * budget check between rounds has to count the run's own rounds itself.
 */
final class GatewayToolLoopSpendTest extends TestCase
{
    private const MODEL_ID = 42;

    public function testTheRunsOwnUnbilledRoundsEndTheRunWhenTheyUseUpWhatIsLeft(): void
    {
        $calls = 0;
        $rates = $this->rates(['allowed' => true, 'budget' => '10.00', 'remaining' => '0.40', 'markup_percent' => 0.0]);

        $this->loop($rates, $this->costs('0.50'))->runComplete(...$this->args($calls, GatewayRunPayer::of(self::MODEL_ID, 'operator')));

        self::assertSame(1, $calls, 'The rounds this run already took use up the rest of the budget.');
    }

    public function testTheMarkupCountsOnTheUnbilledRounds(): void
    {
        $calls = 0;
        $rates = $this->rates(['allowed' => true, 'budget' => '10.00', 'remaining' => '0.40', 'markup_percent' => 100.0]);

        $this->loop($rates, $this->costs('0.25'))->runComplete(...$this->args($calls, GatewayRunPayer::of(self::MODEL_ID, 'operator')));

        self::assertSame(1, $calls, '0.25 raw is 0.50 charged at 100 % markup, more than the 0.40 left.');
    }

    public function testARunWithBudgetLeftAfterItsOwnRoundsTakesTheNextRound(): void
    {
        $calls = 0;
        $rates = $this->rates(['allowed' => true, 'budget' => '10.00', 'remaining' => '5.00', 'markup_percent' => 0.0]);

        $this->loop($rates, $this->costs('0.50'))->runComplete(...$this->args($calls, GatewayRunPayer::of(self::MODEL_ID, 'operator')));

        self::assertSame(2, $calls);
    }

    public function testARunOnTheOwnProviderKeyNeverStopsForTheSynaplanBudget(): void
    {
        $calls = 0;
        $rates = $this->createMock(RateLimitService::class);
        $rates->method('checkLimit')->willReturn(['allowed' => true]);
        $rates->expects(self::never())->method('checkCostBudget');

        $costs = $this->createMock(CostCalculationService::class);
        $costs->expects(self::never())->method('calculateCost');

        $this->loop($rates, $costs)->runComplete(...$this->args($calls, GatewayRunPayer::of(self::MODEL_ID, 'user')));

        self::assertSame(2, $calls, 'A BYO-key run is metered at zero cost; the budget does not apply to it.');
    }

    /**
     * The long-context rates belong to one request whose prompt passes the
     * limit. The guard prices the rounds taken so far as one sum, so it names
     * the largest of them as well (#4137).
     */
    public function testTheGuardPricesTheRunSoFarOnItsLargestRound(): void
    {
        $calls = 0;
        $priced = [];
        $rates = $this->rates(['allowed' => true, 'budget' => '10.00', 'remaining' => '5.00', 'markup_percent' => 0.0]);
        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('calculateCost')->willReturnCallback(static function (?int ...$usage) use (&$priced): CostResult {
            $priced[] = [$usage[0], $usage[7] ?? null];

            return new CostResult('0.01', '0.01', '0', '0', [], (int) $usage[0]);
        });

        $this->loop($rates, $costs)->runComplete(...$this->args($calls, GatewayRunPayer::of(self::MODEL_ID, 'operator'), toolRounds: 2));

        self::assertSame(3, $calls);
        self::assertContains([15, 15], $priced, 'After one round the sum is that round.');
        self::assertContains([30, 15], $priced, 'After two rounds of 15 the sum is 30 and the largest request still 15.');
    }

    /**
     * @param array<string, mixed> $budget
     */
    private function rates(array $budget): RateLimitService
    {
        $rates = $this->createStub(RateLimitService::class);
        $rates->method('checkLimit')->willReturn(['allowed' => true]);
        $rates->method('checkCostBudget')->willReturn($budget);

        return $rates;
    }

    private function costs(string $total): CostCalculationService
    {
        $costs = $this->createMock(CostCalculationService::class);
        $costs->expects(self::atLeastOnce())->method('calculateCost')
            ->with(15, 5, 0, 0, self::MODEL_ID, null, 0, 15)
            ->willReturn(new CostResult($total, $total, '0', '0', [], 15));

        return $costs;
    }

    private function loop(RateLimitService $rates, CostCalculationService $costs): GatewayToolLoop
    {
        $server = new McpServerConfig();
        $server->setUserId(5)->setName('local')->setUrl('https://example.test/mcp')->setEnabled(true);
        (new \ReflectionProperty(McpServerConfig::class, 'id'))->setValue($server, 1);

        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturnMap([[1, 5, $server]]);

        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willReturn(['content' => [['type' => 'text', 'text' => 'hit']], 'isError' => false]);

        $config = $this->createStub(MessagesGatewayConfig::class);
        $config->method('mcpMaxIterations')->willReturn(8);
        $config->method('webSearchMaxRounds')->willReturn(2);

        return new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createStub(\App\Service\Mcp\McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $client,
                $servers,
                new NativeToolRegistry($this->createStub(WebSearchTool::class), $this->createStub(WebFetchTool::class)),
                $this->createStub(AnalyzeImageTool::class),
            ),
            $config,
            $rates,
            new NullLogger(),
            costs: $costs,
        );
    }

    /**
     * The first rounds ask for Synaplan's tool, the one after them answers.
     *
     * @return array<int|string, mixed>
     */
    private function args(int &$calls, GatewayRunPayer $payer, int $toolRounds = 1): array
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(5);

        $translator = $this->createStub(MessagesTranslatorInterface::class);
        $translator->method('complete')->willReturnCallback(static function () use (&$calls, $toolRounds): array {
            ++$calls;
            $content = $calls <= $toolRounds
                ? [['type' => 'tool_use', 'id' => 'toolu_'.$calls, 'name' => 'mcp__1__rag_search', 'input' => ['query' => 'q']]]
                : [['type' => 'text', 'text' => 'done']];
            $stop = $calls <= $toolRounds ? 'tool_use' : 'end_turn';

            return [
                'status' => 200,
                'headers' => [],
                'body' => ['id' => 'msg_'.$calls, 'type' => 'message', 'role' => 'assistant', 'content' => $content, 'stop_reason' => $stop],
                'usage' => new MessagesUsage(15, 5, 0, 0, $stop),
            ];
        });

        $snapshot = [
            'tools' => [['name' => 'mcp__1__rag_search', 'description' => 'search', 'input_schema' => ['type' => 'object']]],
            'dispatch' => [
                'mcp__1__rag_search' => [
                    'kind' => GatewayToolCatalog::KIND_MCP,
                    'serverId' => 1,
                    'tool' => 'rag_search',
                    'annotations' => ['readOnlyHint' => true],
                ],
            ],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_NONE,
        ];

        return [
            ['model' => 'claude-sonnet-4-6', 'max_tokens' => 64, 'messages' => [['role' => 'user', 'content' => 'hi']]],
            ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            $translator,
            $user,
            $snapshot,
            [],
            $payer,
        ];
    }
}
