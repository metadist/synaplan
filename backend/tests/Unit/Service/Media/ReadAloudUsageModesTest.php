<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\AI\Credential\HiggsfieldCredentialResolver;
use App\AI\Health\ModelHealthRecorder;
use App\AI\Interface\ReportsSpeechUsageInterface;
use App\AI\Interface\TextToSpeechProviderInterface;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Pipeline\Hook\RateLimitHook;
use App\AI\Pipeline\Hook\RequestContextHook;
use App\AI\Pipeline\Hook\UsageHook;
use App\AI\Pipeline\UsageHookConfig;
use App\AI\Pipeline\UsageHookMode;
use App\AI\Service\AiFacade;
use App\AI\Service\ProviderRegistry;
use App\Entity\Config;
use App\Entity\Model;
use App\Entity\Subscription;
use App\Entity\User;
use App\Model\SpeechTokenUsage;
use App\Repository\ConfigRepository;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Email\InternalEmailService;
use App\Service\Exception\RateLimitExceededException;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Infrastructure\CircuitBreaker;
use App\Service\Media\ReadAloud;
use App\Service\ModelConfigService;
use App\Service\Notification\DiscordNotificationService;
use App\Service\RateLimitService;
use App\Service\Setup\FreshInstallDefaults;
use App\Service\Usage\AiPipelineMeter;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\LegacyUsageWriter;
use App\Service\Usage\TranscriptionUsageRecorder;
use App\Tests\Support\CostBudgetDoubles;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * One read-aloud request, from the service to the `BUSELOG` insert, in each
 * mode of `AI.USAGE_HOOK` (#4138): the caller's writer and the pipeline hook
 * are both there, and together they store one row.
 */
final class ReadAloudUsageModesTest extends TestCase
{
    use CostBudgetDoubles;

    private const USER_ID = 7;
    private const GEMINI_TTS = 451;

    /** @var list<array<string, mixed>> */
    private array $buselog = [];

    /** @var list<array<string, mixed>> */
    private array $mismatches = [];

    private int $providerCalls = 0;

    protected function tearDown(): void
    {
        LegacyUsageWriter::bind(null);
        UsageHookConfig::setModeOverride(null);
    }

    public function testASentenceReadAloudIsOneRowInEveryMode(): void
    {
        $rowsByMode = [];
        foreach ([UsageHookMode::Legacy, UsageHookMode::Shadow, UsageHookMode::On] as $mode) {
            $rowsByMode[$mode->value] = $this->readAloud($mode);
            self::assertSame([], $this->mismatches, sprintf('The writer and the hook must agree under mode %s.', $mode->value));
        }

        self::assertCount(1, $rowsByMode['legacy']);
        $row = $rowsByMode['legacy'][0];
        self::assertSame('READ_ALOUD', $row['action']);
        self::assertSame(['google', 'gemini-3.8-flash-tts', self::GEMINI_TTS], [$row['provider'], $row['model'], $row['model_id']]);
        // The speech tokens the provider reported after the last chunk: 6 of text in, 45 of audio out.
        self::assertSame([6, 45, 51], [$row['prompt_tokens'], $row['completion_tokens'], $row['tokens']]);
        self::assertGreaterThan(0.0, (float) $row['cost']);
        self::assertSame($rowsByMode['legacy'], $rowsByMode['shadow']);
        self::assertSame($rowsByMode['legacy'], $rowsByMode['on']);
    }

    /**
     * A plan allows a few stored audios a month. Reading an answer aloud asks
     * for one stream per sentence: it is paid from the budget, and it neither
     * needs nor uses up that allowance.
     */
    public function testAnAccountThatUsedUpItsAudiosCanStillHaveAnAnswerReadAloud(): void
    {
        foreach ([UsageHookMode::Legacy, UsageHookMode::Shadow, UsageHookMode::On] as $mode) {
            $rows = $this->readAloud($mode, ['AUDIOS_MONTHLY' => 20], used: 20);

            self::assertSame(['READ_ALOUD'], array_column($rows, 'action'), sprintf('Under mode %s.', $mode->value));
        }
    }

    public function testALimitAnOperatorSetOnReadAloudIsKeptBeforeTheProviderIsCalled(): void
    {
        foreach ([UsageHookMode::Legacy, UsageHookMode::Shadow, UsageHookMode::On] as $mode) {
            try {
                $this->readAloud($mode, ['READ_ALOUD_HOURLY' => 20], used: 20);
                self::fail(sprintf('The request must be refused under mode %s.', $mode->value));
            } catch (RateLimitExceededException $refusal) {
                self::assertSame(20, $refusal->limit);
            }
            self::assertSame(0, $this->providerCalls);
            self::assertSame([], $this->buselog);
        }
    }

    /**
     * A new installation gives the Free plan no usage until an administrator
     * assigns a plan ({@see FreshInstallDefaults}). Read-aloud is on that list:
     * a quota of 0 refuses, it does not mean "no limit".
     */
    public function testTheClosedDefaultOfANewInstallationRefusesReadAloud(): void
    {
        self::assertContains('READ_ALOUD_TOTAL', FreshInstallDefaults::FREE_PLAN_QUOTAS);

        foreach ([UsageHookMode::Legacy, UsageHookMode::Shadow, UsageHookMode::On] as $mode) {
            try {
                $this->readAloud($mode, ['READ_ALOUD_TOTAL' => 0], level: 'NEW');
                self::fail(sprintf('The request must be refused under mode %s.', $mode->value));
            } catch (RateLimitExceededException $refusal) {
                self::assertSame(0, $refusal->limit);
            }
            self::assertSame(0, $this->providerCalls);
        }
    }

    /**
     * The provider has made the sentence when its first chunk arrives. A
     * listener who stops there has no hook row in any mode, so the caller's
     * writer leaves the one row, with the characters it knows.
     */
    public function testAListenerWhoLeavesAfterTheFirstChunkIsOneRowInEveryMode(): void
    {
        foreach ([UsageHookMode::Legacy, UsageHookMode::Shadow, UsageHookMode::On] as $mode) {
            $rows = $this->readAloud($mode, leavesEarly: true);

            self::assertSame(['READ_ALOUD'], array_column($rows, 'action'), sprintf('Under mode %s.', $mode->value));
            self::assertSame(self::GEMINI_TTS, $rows[0]['model_id']);
            self::assertSame([], $this->mismatches, sprintf('Under mode %s.', $mode->value));
        }
    }

    /**
     * @param array<string, int> $limits      settings of the account's `RATELIMITS_<level>` group
     * @param int                $used        the rows every limit counts
     * @param bool               $leavesEarly the listener reads one chunk of two and goes
     * @param string             $level       the plan of the account; `NEW` is the Free plan
     *
     * @return list<array<string, mixed>> the `BUSELOG` rows of the request
     */
    private function readAloud(UsageHookMode $mode, array $limits = [], int $used = 0, bool $leavesEarly = false, string $level = 'PRO'): array
    {
        $this->buselog = [];
        $this->mismatches = [];
        $this->providerCalls = 0;
        UsageHookConfig::setModeOverride($mode);

        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);
        $user->method('getRateLimitLevel')->willReturn($level);
        $user->method('getUserLevel')->willReturn($level);
        $user->method('getSubscriptionData')->willReturn([]);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn(self::GEMINI_TTS);
        $model->method('getService')->willReturn('Google');
        $model->method('getProviderId')->willReturn('gemini-3.8-flash-tts');
        $model->method('getPriceIn')->willReturn(0.50);
        $model->method('getPriceOut')->willReturn(9.00);
        $model->method('getInUnit')->willReturn('per1M');
        $model->method('getOutUnit')->willReturn('per1M');
        $model->method('isPriceKnown')->willReturn(true);
        $model->method('getJson')->willReturn(['audio_tokens_per_second' => 25]);
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $models->method('findIdByServiceProviderIdAndTag')->willReturn(self::GEMINI_TTS);

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn((string) $used);
        $connection->method('fetchAssociative')->willReturn(['used' => (string) $used, 'oldest' => (string) (time() - 60)]);
        $connection->method('lastInsertId')->willReturn('1');
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []): int {
            if (str_contains($sql, 'INSERT INTO BUSELOG')) {
                $this->buselog[] = [
                    'action' => (string) ($params['action'] ?? ''),
                    'provider' => (string) ($params['provider'] ?? ''),
                    'model' => (string) ($params['model'] ?? ''),
                    'model_id' => isset($params['model_id']) ? (int) $params['model_id'] : null,
                    'prompt_tokens' => (int) ($params['prompt_tokens'] ?? 0),
                    'completion_tokens' => (int) ($params['completion_tokens'] ?? 0),
                    'tokens' => (int) ($params['tokens'] ?? 0),
                    'cost' => number_format((float) ($params['cost'] ?? 0), 6, '.', ''),
                ];
            }

            return 1;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn('10');
        $config->method('findBy')->willReturn(array_map(
            static fn (string $setting, int $value): Config => new Config()->setOwnerId(0)->setGroup('RATELIMITS_'.$level)->setSetting($setting)->setValue((string) $value),
            array_keys($limits),
            $limits,
        ));
        $billing = $this->createStub(BillingService::class);
        $billing->method('isEnabled')->willReturn(true);
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);
        $costs = new CostCalculationService($models, $history, new NullLogger());
        $subscription = $this->createStub(Subscription::class);
        $subscription->method('getCostBudgetMonthly')->willReturn('50.00');
        $subscriptions = $this->createStub(SubscriptionRepository::class);
        $subscriptions->method('findOneBy')->willReturn($subscription);
        $topups = $this->createStub(TopupRepository::class);
        $topups->method('sumForUserInPeriod')->willReturn(0.0);
        $rateLimits = new RateLimitService($config, $em, new NullLogger(), new PlanLimitEnforcement($billing, $this->createStub(ConfigRepository::class)), $costs, $this->costBudgetCalculator($subscriptions, $topups));

        $mismatchLogger = new class(function (array $context): void {
            $this->mismatches[] = $context;
        }) extends AbstractLogger {
            /** @param \Closure(array<string, mixed>): void $record */
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ('ai.usage_mismatch' === ($context['event'] ?? null)) {
                    ($this->record)($context);
                }
            }
        };
        $meter = new AiPipelineMeter($rateLimits, $costs, $users, $models, new UsageHookConfig(), logger: $mismatchLogger);

        $provider = $this->createStubForIntersectionOfInterfaces([TextToSpeechProviderInterface::class, ReportsSpeechUsageInterface::class]);
        $provider->method('getName')->willReturn('google');
        $provider->method('getStreamContentType')->willReturn('audio/wav');
        $provider->method('synthesizeStream')->willReturnCallback(function (): \Generator {
            ++$this->providerCalls;

            return (static function (): \Generator {
                yield 'audio';
                yield 'more';
            })();
        });
        $provider->method('takeSpeechUsage')->willReturn(new SpeechTokenUsage(6, 45, 1.8));
        $registry = $this->createStub(ProviderRegistry::class);
        $registry->method('getTextToSpeechProvider')->willReturn($provider);
        $modelConfig = $this->createStub(ModelConfigService::class);
        $modelConfig->method('getDefaultModel')->willReturn(self::GEMINI_TTS);
        $modelConfig->method('getProviderForModel')->willReturn('google');
        $modelConfig->method('getModelName')->willReturn('gemini-3.8-flash-tts');

        $cache = new ArrayAdapter();
        $facade = new AiFacade(
            $registry,
            $modelConfig,
            $this->createStub(CircuitBreaker::class),
            new NullLogger(),
            new UserUploadPathBuilder(),
            $this->createStub(DiscordNotificationService::class),
            $this->createStub(InternalEmailService::class),
            $cache,
            $cache,
            $this->createStub(HiggsfieldCredentialResolver::class),
            $this->createStub(TranscriptionUsageRecorder::class),
            $this->createStub(ModelHealthRecorder::class),
            sys_get_temp_dir(),
        );
        $facade->setPipeline(new AiCallPipeline([new RequestContextHook(), new RateLimitHook($meter), new UsageHook($meter)]));

        $budgetGate = $this->createStub(PremiumFeatureGate::class);
        $budgetGate->method('isCostBudgetEnforced')->willReturn(true);
        $audio = new ReadAloud($facade, $rateLimits, $budgetGate, new NullLogger())->open($user, 'Guten Morgen zusammen.', 'de', [])['generator'];
        if ($leavesEarly) {
            self::assertSame('audio', $audio->current());
            unset($audio);
        } else {
            self::assertSame(['audio', 'more'], iterator_to_array($audio, false));
        }
        $meter->reset();

        return $this->buselog;
    }
}
