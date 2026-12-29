<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCapability;
use App\AI\Stream\StreamTextCapture;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\CostBudgetCalculator;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\StripePriceMap;
use App\Service\Exception\StreamCancelledException;
use App\Service\RateLimitService;
use App\Service\Usage\AiChatUsageMeter;
use App\Service\Usage\AiPipelineMeter;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\LegacyUsageWriter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The stored row of a stream the person stopped (#4142). Where a rule gives
 * the tokens the prompt wrote to the provider's cache, the row holds them;
 * its prompt and completion tokens stay the ones the byte estimate of
 * {@see RateLimitService::recordUsage()} gives a row without usage.
 */
final class RateLimitServiceStoppedStreamTest extends TestCase
{
    /** 20,000 bytes are 5,000 tokens: above the 4,096 from which Gemini 4 writes a prompt. */
    private const PROMPT_BYTES = 20_000;
    private const ANSWER_BYTES = 6_000;

    private ?AiPipelineMeter $bound = null;

    protected function setUp(): void
    {
        $this->bound = LegacyUsageWriter::meter();
        LegacyUsageWriter::bind(null);
    }

    protected function tearDown(): void
    {
        LegacyUsageWriter::bind($this->bound);
    }

    public function testAStoppedGemini4StreamIsStoredWithItsPromptAsWritten(): void
    {
        $row = $this->storedRow('google', 'gemini-4-carbon');

        self::assertSame(5_000, $row['prompt_tokens']);
        self::assertSame(1_500, $row['completion_tokens']);
        self::assertSame(5_000, $row['cache_creation_tokens']);
        self::assertSame(0, $row['cached_tokens']);
        self::assertSame(1, $row['estimated']);
    }

    public function testTheTokensAreTheOnesOfTheByteEstimate(): void
    {
        $estimatedFromBytes = $this->storedRow('deepseek', 'deepseek-chat');
        $withWrittenTokens = $this->storedRow('google', 'gemini-4-carbon');

        self::assertSame(0, $estimatedFromBytes['cache_creation_tokens']);
        self::assertSame(1, $estimatedFromBytes['estimated']);
        foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $count) {
            self::assertSame($estimatedFromBytes[$count], $withWrittenTokens[$count], $count);
        }
    }

    public function testAStreamStoppedBeforeItsFirstTextIsStoredWithItsPrompt(): void
    {
        $row = $this->storedRow('google', 'gemini-4-carbon', answerBytes: 0);

        self::assertSame(5_000, $row['prompt_tokens']);
        self::assertSame(0, $row['completion_tokens']);
        self::assertSame(5_000, $row['cache_creation_tokens']);
    }

    /** @return array<string, mixed> the parameters of the stored `BUSELOG` row */
    private function storedRow(string $provider, string $model, int $answerBytes = self::ANSWER_BYTES): array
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
        $user->method('getId')->willReturn(3);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        $limits = new RateLimitService(
            $this->createStub(ConfigRepository::class),
            $em,
            new NullLogger(),
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_1RealProId'])), $this->createStub(ConfigRepository::class)),
            $this->costs($provider, $model),
            $this->createStub(CostBudgetCalculator::class),
        );

        $streamed = StreamTextCapture::wrap(static function (): void {});
        if ($answerBytes > 0) {
            $streamed->hearing($streamed)(str_repeat('a', $answerBytes));
        }

        $recorded = new AiChatUsageMeter($limits, $users, $this->createStub(ModelRepository::class), new NullLogger())->recordStopped(
            new StreamCancelledException('Stream cancelled by user'),
            new AiCall(
                capability: AiCapability::ChatStream,
                provider: $provider,
                model: $model,
                context: new AiCallContext(userId: 3, source: AiCallSource::ChatStream),
                payload: AiCallPayload::chat([['role' => 'user', 'content' => str_repeat('p', self::PROMPT_BYTES)]]),
                options: AiCallOptions::fromArray(['model_id' => 42], stream: true),
            ),
            $streamed,
            [],
        );

        self::assertNotNull($recorded);
        self::assertIsArray($stored);

        return $stored;
    }

    private function costs(string $provider, string $providerId): CostCalculationService
    {
        $model = $this->createStub(Model::class);
        $model->method('getService')->willReturn($provider);
        $model->method('getProviderId')->willReturn($providerId);
        $model->method('getPriceIn')->willReturn(4.0);
        $model->method('getPriceOut')->willReturn(20.0);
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
