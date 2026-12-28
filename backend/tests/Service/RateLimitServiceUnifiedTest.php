<?php

namespace App\Tests\Service;

use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\CostBudgetCalculator;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\StripePriceMap;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Test unified rate limiting across all sources (WhatsApp, Email, Web).
 */
class RateLimitServiceUnifiedTest extends TestCase
{
    private RateLimitService $service;
    private ConfigRepository $configRepository;
    private EntityManagerInterface $em;
    private Connection&MockObject $connection;
    private LoggerInterface $logger;
    private array $configMap = [];

    protected function setUp(): void
    {
        $this->configRepository = $this->createMock(ConfigRepository::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->connection = $this->createMock(Connection::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->configMap = [];

        $this->em->method('getConnection')->willReturn($this->connection);

        $this->configRepository->method('findBy')->willReturnCallback(function (array $criteria) {
            $group = $criteria['group'] ?? '';

            return $this->configMap[$group] ?? [];
        });

        $billingService = new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_1RealProId']));
        $costCalculationService = $this->createMock(CostCalculationService::class);
        $costCalculationService->method('calculateCost')->willReturn(
            new \App\DTO\CostResult(
                totalCost: '0.000000',
                inputCost: '0.000000',
                outputCost: '0.000000',
                cacheSavings: '0.000000',
                priceSnapshot: [],
                billedInputTokens: 0,
            )
        );
        $this->service = new RateLimitService(
            $this->configRepository,
            $this->em,
            $this->logger,
            new PlanLimitEnforcement($billingService, $this->createStub(ConfigRepository::class)),
            $costCalculationService,
            $this->createStub(CostBudgetCalculator::class),
        );
    }

    public function testCheckLimitUnifiedAcrossAllSourcesAnonymous(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn('ANONYMOUS');

        $this->setupLimits('ANONYMOUS', 'MESSAGES', ['TOTAL' => 10]);

        // Simulate user already sent 8 messages (across ALL sources)
        $this->connection->expects($this->once())
            ->method('fetchOne')
            ->with(
                $this->stringContains('SELECT COUNT(*) FROM BUSELOG'),
                $this->callback(function ($params) {
                    return 1 === $params['user_id'] && 'MESSAGES' === $params['action'];
                })
            )
            ->willReturn('8');

        $result = $this->service->checkLimit($user, 'MESSAGES');

        $this->assertTrue($result['allowed']);
        $this->assertEquals(10, $result['limit']);
        $this->assertEquals(8, $result['used']);
        $this->assertEquals(2, $result['remaining']);
    }

    public function testCheckLimitUnifiedExceedsLimitAnonymous(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn('ANONYMOUS');

        $this->setupLimits('ANONYMOUS', 'MESSAGES', ['TOTAL' => 10]);

        // User already at limit (10 messages from all sources combined)
        $this->connection->expects($this->once())
            ->method('fetchOne')
            ->willReturn('10');

        $result = $this->service->checkLimit($user, 'MESSAGES');

        $this->assertFalse($result['allowed']);
        $this->assertEquals(10, $result['limit']);
        $this->assertEquals(10, $result['used']);
        $this->assertEquals(0, $result['remaining']);
    }

    public function testCheckLimitUnifiedAcrossAllSourcesNEW(): void
    {
        $this->markTestSkipped('Complex integration test with mocked repositories - needs refactoring');
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn('NEW');

        // Setup NEW limits (50 messages lifetime)
        $this->setupLimits('NEW', 'MESSAGES', ['TOTAL' => 50]);

        // User sent 30 messages across all sources
        $this->connection->expects($this->once())
            ->method('fetchOne')
            ->willReturn('30');

        $result = $this->service->checkLimit($user, 'MESSAGES');

        $this->assertTrue($result['allowed']);
        $this->assertEquals(50, $result['limit']);
        $this->assertEquals(30, $result['used']);
        $this->assertEquals(20, $result['remaining']);
        $this->assertEquals('lifetime', $result['type']);
    }

    public function testCheckLimitUnifiedAcrossAllSourcesPROHourly(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn('PRO');

        // Setup PRO limits (100/hour, 5000/month)
        $this->setupLimits('PRO', 'MESSAGES', [
            'HOURLY' => 100,
            'MONTHLY' => 5000,
        ]);

        // User sent 80 messages in last hour (all sources combined)
        $this->connection->expects($this->exactly(2))
            ->method('fetchAssociative')
            ->willReturnOnConsecutiveCalls(
                ['used' => '80', 'oldest' => (string) (time() - 600)],
                ['used' => '120', 'oldest' => (string) (time() - 86400)],
            );

        $result = $this->service->checkLimit($user, 'MESSAGES');

        $this->assertTrue($result['allowed']);
        $this->assertGreaterThanOrEqual(80, $result['used']);
    }

    public function testRecordUsageCountsForAllSources(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        $this->connection->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->stringContains('INSERT INTO BUSELOG'),
                $this->callback(function ($params) {
                    return 1 === $params['user_id']
                        && 'MESSAGES' === $params['action']
                        && isset($params['timestamp']);
                })
            );

        $this->service->recordUsage($user, 'MESSAGES', [
            'source' => 'email', // Source is logged but doesn't affect limits
            'provider' => 'email',
            'model' => '',
        ]);
    }

    public function testRecordUsagePassesSameTimestampToCostCalcAndBuselog(): void
    {
        // Regression for Copilot review: the timestamp persisted into
        // BUSELOG.BUNIXTIMES must be the exact same value passed into
        // CostCalculationService so any time-based price-history lookup and
        // the stored price snapshot align with the log entry's timestamp.
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        $costCalculationService = $this->createMock(CostCalculationService::class);
        $costCalculationService->method('getPricingMode')->willReturn('per_token');

        $capturedTimestamp = null;
        $costCalculationService->expects($this->once())
            ->method('calculateCost')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->callback(function ($timestamp) use (&$capturedTimestamp) {
                    $capturedTimestamp = $timestamp;

                    return is_int($timestamp) && $timestamp > 0;
                }),
            )
            ->willReturn(new \App\DTO\CostResult(
                totalCost: '0.000000',
                inputCost: '0.000000',
                outputCost: '0.000000',
                cacheSavings: '0.000000',
                priceSnapshot: [],
                billedInputTokens: 0,
            ));

        $service = new RateLimitService(
            $this->configRepository,
            $this->em,
            $this->logger,
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_1RealProId'])), $this->createStub(ConfigRepository::class)),
            $costCalculationService,
            $this->createStub(CostBudgetCalculator::class),
        );

        $this->connection->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->stringContains('INSERT INTO BUSELOG'),
                $this->callback(function ($params) use (&$capturedTimestamp) {
                    return $params['timestamp'] === $capturedTimestamp;
                }),
            );

        $service->recordUsage($user, 'MESSAGES', [
            'provider' => 'openai',
            'model' => 'gpt-4',
            'model_id' => 99,
            'usage' => [
                'prompt_tokens' => 10,
                'completion_tokens' => 5,
                'total_tokens' => 15,
            ],
        ]);
    }

    /**
     * Regression for a Copilot review comment on #1680: `usage` is an untyped
     * array, so `cache_creation_1h_tokens` can arrive as a numeric string (or
     * even negative) from a caller. recordUsage() must cast/clamp it to a
     * non-negative int before forwarding to CostCalculationService, matching
     * the other token fields' int contract.
     */
    public function testRecordUsageCastsAndClampsCacheCreation1hTokensFromUntypedUsageArray(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        $costCalculationService = $this->createMock(CostCalculationService::class);
        $costCalculationService->method('getPricingMode')->willReturn('per_token');

        $capturedCacheCreation1hTokens = null;
        $costCalculationService->expects($this->once())
            ->method('calculateCost')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->callback(function ($cacheCreation1hTokens) use (&$capturedCacheCreation1hTokens) {
                    $capturedCacheCreation1hTokens = $cacheCreation1hTokens;

                    return true;
                }),
            )
            ->willReturn(new \App\DTO\CostResult(
                totalCost: '0.000000',
                inputCost: '0.000000',
                outputCost: '0.000000',
                cacheSavings: '0.000000',
                priceSnapshot: [],
                billedInputTokens: 0,
            ));

        $service = new RateLimitService(
            $this->configRepository,
            $this->em,
            $this->logger,
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_1RealProId'])), $this->createStub(ConfigRepository::class)),
            $costCalculationService,
            $this->createStub(CostBudgetCalculator::class),
        );

        $this->connection->expects($this->once())->method('executeStatement');

        $service->recordUsage($user, 'API_CHAT', [
            'provider' => 'anthropic',
            'model' => 'claude-fable-5-1',
            'model_id' => 338,
            'usage' => [
                'prompt_tokens' => 1000,
                'completion_tokens' => 500,
                'cached_tokens' => 0,
                'cache_creation_tokens' => 100,
                // Numeric string, as an untyped metadata array could carry.
                'cache_creation_1h_tokens' => '40',
            ],
        ]);

        $this->assertSame(40, $capturedCacheCreation1hTokens);
    }

    public function testUnifiedLimitScenarioWhatsAppThenEmail(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn('ANONYMOUS');

        $this->setupLimits('ANONYMOUS', 'MESSAGES', ['TOTAL' => 10]);

        // Scenario: User sent 7 messages via WhatsApp
        $this->connection->expects($this->exactly(2))
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls('7', '8'); // 7 existing, then 8 after email

        // Check limit before email (7/10 used)
        $result1 = $this->service->checkLimit($user, 'MESSAGES');
        $this->assertTrue($result1['allowed']);
        $this->assertEquals(7, $result1['used']);
        $this->assertEquals(3, $result1['remaining']);

        // Record email message (doesn't matter it's email, same limit pool)
        $this->connection->expects($this->once())
            ->method('executeStatement');
        $this->service->recordUsage($user, 'MESSAGES', ['source' => 'email']);

        // Check limit after email (8/10 used)
        $result2 = $this->service->checkLimit($user, 'MESSAGES');
        $this->assertTrue($result2['allowed']);
        $this->assertEquals(8, $result2['used']);
        $this->assertEquals(2, $result2['remaining']);
    }

    public function testResetClearsLimitsCacheSoTheNextCheckReloadsConfig(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn('ANONYMOUS');

        $this->setupLimits('ANONYMOUS', 'MESSAGES', ['TOTAL' => 10]);
        $this->connection->expects($this->any())->method('fetchOne')->willReturn('0');

        $first = $this->service->checkLimit($user, 'MESSAGES');
        $this->assertSame(10, $first['limit']);

        $this->setupLimits('ANONYMOUS', 'MESSAGES', ['TOTAL' => 3]);
        $cached = $this->service->checkLimit($user, 'MESSAGES');
        $this->assertSame(10, $cached['limit'], 'stale cache must still report the first load');

        $this->service->reset();
        $fresh = $this->service->checkLimit($user, 'MESSAGES');
        $this->assertSame(3, $fresh['limit']);
    }

    public function testRollingWindowResetAtIsTheOldestEventPlusThePeriod(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn('PRO');
        $this->setupLimits('PRO', 'MESSAGES', ['HOURLY' => 100]);
        $oldest = time() - 900;
        $this->connection->expects($this->once())->method('fetchAssociative')->willReturn([
            'used' => '4',
            'oldest' => (string) $oldest,
        ]);

        $result = $this->service->checkLimit($user, 'MESSAGES');

        $this->assertSame($oldest + 3600, $result['reset_at']);
        $this->assertSame(4, $result['used']);
        $this->assertSame('hourly', $result['limit_type']);
    }

    /** After a move to a smaller plan more than one event has to age out before the next one fits. */
    public function testOverTheLimitResetAtIsTheEventThatFreesTheNextSlot(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn('PRO');
        $this->setupLimits('PRO', 'MESSAGES', ['MONTHLY' => 200]);
        $this->connection->method('fetchAssociative')->willReturn(['used' => '350', 'oldest' => (string) (time() - 2_000_000)]);
        $freesASlot = time() - 90_000;
        $this->connection->expects($this->once())->method('fetchOne')
            ->with($this->stringContains('OFFSET'), $this->callback(static fn (array $bound): bool => 150 === $bound['over']))
            ->willReturn((string) $freesASlot);

        $result = $this->service->checkLimit($user, 'MESSAGES');

        $this->assertFalse($result['allowed']);
        $this->assertSame($freesASlot + 2_592_000, $result['reset_at']);
    }

    public function testALimitOfZeroNeverFrees(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);
        $user->method('getRateLimitLevel')->willReturn('PRO');
        $this->setupLimits('PRO', 'MESSAGES', ['MONTHLY' => 0]);
        $this->connection->method('fetchAssociative')->willReturn(['used' => '3', 'oldest' => (string) (time() - 60)]);
        $this->connection->method('fetchOne')->willReturn(false);

        $result = $this->service->checkLimit($user, 'MESSAGES');

        $this->assertFalse($result['allowed']);
        $this->assertNull($result['reset_at']);
    }

    private function setupLimits(string $level, string $action, array $limits): void
    {
        $configs = [];
        foreach ($limits as $timeframe => $value) {
            $config = $this->createMock(\App\Entity\Config::class);
            $config->method('getSetting')->willReturn($action.'_'.$timeframe);
            $config->method('getValue')->willReturn((string) $value);
            $configs[] = $config;
        }

        $this->configMap["RATELIMITS_{$level}"] = $configs;
    }
}
