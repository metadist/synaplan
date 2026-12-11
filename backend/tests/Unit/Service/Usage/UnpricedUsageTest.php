<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\DTO\CostResult;
use App\Entity\User;
use App\Model\UnpricedCall;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\RateLimitService;
use App\Service\Usage\AiUsageSpecBuilder;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * A model call that no catalog row prices is stored as "price unknown",
 * not as a free call.
 */
final class UnpricedUsageTest extends TestCase
{
    private const NO_PRICE = ['0.000000', '0.000000', '0.000000', '0.000000', [], 0];

    /**
     * @return iterable<string, array{CostResult, array<string, mixed>, ?string, bool}>
     */
    public static function rows(): iterable
    {
        $unpriced = new CostResult(...self::NO_PRICE);
        // Shapes as CostCalculationService returns them: a catalog row read leaves `source`.
        $catalog = new CostResult('0.001000', '0.000400', '0.000600', '0.000000', ['price_in' => '1.00000000', 'price_out' => '5.00000000', 'in_unit' => 'per1M', 'out_unit' => 'per1M', 'cache_price_in' => null, 'source' => 'model', 'price_known' => true], 10);
        $freeMedia = new CostResult('0.000000', '0.000000', '0.000000', '0.000000', ['price_in' => '0.00000000', 'price_out' => '0.00000000', 'in_unit' => 'free', 'out_unit' => 'free', 'cache_price_in' => null, 'source' => 'model'], 0);
        $reported = new CostResult('0.002000', '0.000800', '0.001200', '0.000000', ['price_known' => true, 'cost_source' => 'provider', 'catalog_cost' => '0.000000'], 10);
        $lostReport = new CostResult('0.000000', '0.000000', '0.000000', '0.000000', ['cost_source' => 'catalog'], 10);

        yield 'vision fallback on a model with no catalog row' => [$unpriced, ['provider' => 'openai', 'model' => 'gpt-4o'], 'VISION', true];
        yield 'chat model id lost on a cancelled stream' => [$unpriced, ['provider' => 'anthropic', 'model' => 'claude-sonnet-5'], 'MESSAGES', true];
        yield 'provider named no usable amount' => [$lostReport, ['provider' => 'openrouter', 'model' => 'x/y'], 'MESSAGES', true];
        yield 'preview has no action' => [$unpriced, ['provider' => 'groq', 'model' => 'qwen/qwen3.6-27b'], null, true];
        yield 'provider alias' => [$unpriced, ['provider' => 'Hugging Face', 'model' => 'moonshotai/Kimi-K2.6:deepinfra'], 'VISION', true];
        yield 'catalog provider that reported no model' => [$unpriced, ['provider' => 'openai', 'model' => 'unknown'], 'VISION', true];
        yield 'catalog price' => [$catalog, ['provider' => 'openai', 'model' => 'gpt-6-luna'], 'VISION', false];
        yield 'free catalog media row' => [$freeMedia, ['provider' => 'whisper', 'model' => 'whisper-large-v3'], 'TRANSCRIPTION', false];
        yield 'provider reported the amount' => [$reported, ['provider' => 'openrouter', 'model' => 'x/y'], 'MESSAGES', false];
        yield 'own provider key' => [$unpriced, ['provider' => 'openai', 'model' => 'gpt-4o', 'zero_cost' => true], 'MESSAGES', false];
        yield 'tool call' => [$unpriced, ['provider' => 'mcp', 'model' => 'server:17/search-flight'], 'TOOLS', false];
        yield 'turn answered by the planner' => [$unpriced, ['provider' => 'unknown', 'model' => 'unknown'], 'MESSAGES', false];
        yield 'row the facade metered' => [$unpriced, ['provider' => '', 'model' => ''], 'MESSAGES', false];
        yield 'no provider named' => [$unpriced, [], 'FILE_ANALYSIS', false];
        yield 'research notice' => [$unpriced, ['provider' => 'research', 'model' => 'research'], 'MESSAGES', false];
        yield 'slash hint' => [$unpriced, ['provider' => 'none', 'model' => 'none'], 'MESSAGES', false];
        yield 'blocked injection' => [$unpriced, ['provider' => 'guard', 'model' => 'guard'], 'MESSAGES', false];
        yield 'test provider' => [$unpriced, ['provider' => 'test', 'model' => 'test-text2vid'], 'MESSAGES', false];
    }

    /**
     * @param array<string, mixed> $metadata
     */
    #[DataProvider('rows')]
    public function testOnlyAModelCallWithoutAPriceIsUnpriced(CostResult $cost, array $metadata, ?string $action, bool $expected): void
    {
        self::assertSame($expected, UnpricedCall::isUnpriced($cost, $metadata, $action));
    }

    public function testMarkKeepsTheFiguresAndSaysThePriceIsUnknown(): void
    {
        $marked = UnpricedCall::mark(new CostResult('0.000000', '0.000000', '0.000000', '0.000000', ['cost_source' => 'catalog'], 42));

        self::assertSame(['cost_source' => 'catalog', 'price_known' => false], $marked->priceSnapshot);
        self::assertSame('0.000000', $marked->totalCost);
        self::assertSame(42, $marked->billedInputTokens);
    }

    public function testRecordedRowSaysThePriceIsUnknownAndWarnsWithProviderAndModel(): void
    {
        $stored = [];
        $logger = new BufferingLogger();
        $limits = $this->limits(new CostResult(...self::NO_PRICE), $stored, $logger);

        $recorded = $limits->recordUsage($this->user(), 'VISION', [
            'provider' => 'openai',
            'model' => 'gpt-4o',
            'usage' => ['prompt_tokens' => 3700, 'completion_tokens' => 120, 'total_tokens' => 3820],
        ]);

        self::assertFalse($recorded->priceKnown);
        self::assertSame('{"price_known":false}', $stored['price_snapshot']);
        self::assertSame([[
            'Usage recorded without a catalog price',
            ['action' => 'VISION', 'provider' => 'openai', 'model' => 'gpt-4o', 'model_id' => null],
        ]], self::warnings($logger));
    }

    public function testPricedRowStaysQuiet(): void
    {
        $stored = [];
        $logger = new BufferingLogger();
        $limits = $this->limits(new CostResult('0.001000', '0.000400', '0.000600', '0.000000', ['price_known' => true], 10), $stored, $logger);

        $recorded = $limits->recordUsage($this->user(), 'VISION', ['provider' => 'openai', 'model' => 'gpt-6-luna', 'model_id' => 378, 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]]);

        self::assertTrue($recorded->priceKnown);
        self::assertSame([], self::warnings($logger));
    }

    public function testPreviewSaysThePriceIsUnknown(): void
    {
        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('getPricingMode')->willReturn('per_token');
        $costs->method('calculateCost')->willReturn(new CostResult(...self::NO_PRICE));
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('getMarkupPercent')->willReturn(10.0);
        $builder = new AiUsageSpecBuilder($costs, $limits, $this->createStub(ModelRepository::class));

        self::assertFalse($builder->preview(['provider' => 'groq', 'model' => 'qwen/qwen3.6-27b', 'usage' => ['prompt_tokens' => 5]])->priceKnown);
        self::assertTrue($builder->preview(['provider' => 'none', 'model' => 'none', 'usage' => ['prompt_tokens' => 5]])->priceKnown);
    }

    /**
     * @param array<string, mixed> $stored
     */
    private function limits(CostResult $cost, array &$stored, BufferingLogger $logger): RateLimitService
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []) use (&$stored): int {
            if (str_contains($sql, 'INSERT INTO BUSELOG')) {
                $stored = $params;
            }

            return 1;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn('10');
        $costs = $this->createStub(CostCalculationService::class);
        $costs->method('getPricingMode')->willReturn('per_token');
        $costs->method('calculateCost')->willReturn($cost);

        return new RateLimitService(
            $config,
            $em,
            $logger,
            new PlanLimitEnforcement($this->createStub(BillingService::class), $this->createStub(ConfigRepository::class)),
            $costs,
            $this->createStub(SubscriptionRepository::class),
            $this->createStub(TopupRepository::class),
        );
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
    }

    /**
     * @return list<array{string, array<string, mixed>}>
     */
    private static function warnings(BufferingLogger $logger): array
    {
        $warnings = [];
        foreach ($logger->cleanLogs() as [$level, $message, $context]) {
            if ('warning' === $level) {
                $warnings[] = [(string) $message, $context];
            }
        }

        return $warnings;
    }
}
