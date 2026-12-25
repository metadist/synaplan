<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Tools\MessagesToolTurn;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\CostBudgetCalculator;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\StripePriceMap;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The usage row of a gateway run holds the sum over the rounds of its tool
 * loop. The long-context rates of a model belong to one request whose prompt
 * passes the limit, so the row is priced on its largest round (#4137).
 *
 * The model is `gpt-6.2-sol`: 2 / 10 per 1M, above 272,000 prompt tokens 4 / 15.
 */
final class RateLimitServiceLongContextTest extends TestCase
{
    public function testARunOfTenOrdinaryRoundsIsStoredAtTheStandardRates(): void
    {
        $run = new MessagesUsage();
        for ($round = 0; $round < 10; ++$round) {
            $run = MessagesToolTurn::sumUsage($run, new MessagesUsage(inputTokens: 30_000, outputTokens: 1_000));
        }

        // 300000 * 2/1M + 10000 * 10/1M
        self::assertSame('0.700000', $this->storedCost($run));
    }

    public function testOneRequestOfTheSameSizeIsStoredAtTheLongContextRates(): void
    {
        // 300000 * 4/1M + 10000 * 15/1M
        self::assertSame('1.350000', $this->storedCost(new MessagesUsage(inputTokens: 300_000, outputTokens: 10_000)));
    }

    private function storedCost(MessagesUsage $usage): string
    {
        $stored = null;
        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $params) use (&$stored): int {
            if (str_contains($sql, 'INSERT INTO BUSELOG')) {
                $stored = $params;
            }

            return 1;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(1);

        $service = new RateLimitService(
            $this->createStub(ConfigRepository::class),
            $em,
            new NullLogger(),
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_1RealProId'])), $this->createStub(ConfigRepository::class)),
            $this->costs(),
            $this->createStub(CostBudgetCalculator::class),
        );
        $service->recordUsage($user, 'API_CHAT', [
            'provider' => 'openai',
            'model' => 'gpt-6.2-sol',
            'model_id' => 42,
            'source' => 'MESSAGES_API',
            'key_source' => 'operator',
            'usage' => $usage->toRateLimitUsage(),
        ]);

        self::assertIsArray($stored);

        return (string) $stored['cost'];
    }

    private function costs(): CostCalculationService
    {
        $model = $this->createStub(Model::class);
        $model->method('getService')->willReturn('OpenAI');
        $model->method('getProviderId')->willReturn('gpt-6.2-sol');
        $model->method('getPriceIn')->willReturn(2.0);
        $model->method('getPriceOut')->willReturn(10.0);
        $model->method('getInUnit')->willReturn('per1M');
        $model->method('getOutUnit')->willReturn('per1M');
        $model->method('getJson')->willReturn([]);

        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);

        return new CostCalculationService($models, $history, new NullLogger());
    }
}
