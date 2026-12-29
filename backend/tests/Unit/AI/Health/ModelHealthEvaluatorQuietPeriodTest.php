<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Health;

use App\AI\Health\FailureClassifier;
use App\AI\Health\FailureKind;
use App\AI\Health\ModelAutoDisabler;
use App\AI\Health\ModelHealthAlert;
use App\AI\Health\ModelHealthAlerter;
use App\AI\Health\ModelHealthConfig;
use App\AI\Health\ModelHealthEvaluator;
use App\AI\Health\ModelHealthRecorder;
use App\AI\Health\ModelHealthState;
use App\AI\Health\Probe\ModelListProbeInterface;
use App\AI\Health\Probe\ModelListProbeRegistry;
use App\AI\Health\Probe\ProbeResult;
use App\AI\Service\ModelProbeResult;
use App\AI\Service\ProviderDisplayNames;
use App\AI\Service\ProviderRegistry;
use App\Entity\Model;
use App\Entity\ModelHealth;
use App\Repository\ConfigRepository;
use App\Repository\ModelHealthRepository;
use App\Repository\ModelRepository;
use App\Service\Email\InternalEmailService;
use App\Service\Notification\DiscordNotificationService;
use App\Service\Usage\UsageFailureLogger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The incident mail is once per model per day. A model that stays offline, or
 * that recovers and fails again, does not page again until that day has passed.
 * A different model still pages the same day, and a still-broken model is not
 * announced as recovered just because its message is being held back.
 */
#[AllowMockObjectsWithoutExpectations]
final class ModelHealthEvaluatorQuietPeriodTest extends TestCase
{
    /** @var array<int, ModelHealth> */
    private array $healthRows = [];

    private ArrayAdapter $alertCache;

    private InternalEmailService&MockObject $email;

    private DiscordNotificationService&MockObject $discord;

    protected function setUp(): void
    {
        $this->healthRows = [];
        $this->alertCache = new ArrayAdapter();
        $this->email = $this->createMock(InternalEmailService::class);
        $this->discord = $this->createMock(DiscordNotificationService::class);
    }

    public function testModelsThatStayOfflineAreReportedOnceAndNotCleared(): void
    {
        $this->email->expects(self::once())->method('sendModelHealthAlert');
        $this->discord->expects(self::once())->method('notifyModelHealth');

        $voice = self::model(1, 'xAI', 'grok-voice-3.0', 'Grok Voice 3');
        $grok = self::model(2, 'xAI', 'grok-4.20', 'Grok 4.20');
        $evaluator = $this->evaluatorFor([
            'xAI' => [
                'grok-voice-3.0' => [$voice],
                'grok-4.20' => [$grok],
            ],
        ], ['grok-4.5']);

        $first = $evaluator->run();
        self::assertCount(1, $first->alertsRaised);
        self::assertEqualsCanonicalizing(
            ['Grok Voice 3', 'Grok 4.20'],
            $first->alertsRaised[0]->modelNames,
        );
        self::assertSame([], $first->alertsResolved);
        self::assertGreaterThan(0, $this->healthRows[1]->getLastAlerted());
        self::assertGreaterThan(0, $this->healthRows[2]->getLastAlerted());

        $second = $evaluator->run();
        self::assertSame([], $second->alertsRaised, 'The same models must stay quiet while they are still offline');
        self::assertSame([], $second->alertsResolved, 'Holding a message back is not a recovery');
        self::assertSame(ModelHealthState::Offline, $second->verdicts[0]->state);
    }

    public function testADifferentModelIsReportedWhileAnEarlierOneStaysQuiet(): void
    {
        $this->healthRows[1] = (new ModelHealth())
            ->setModelId(1)
            ->setLastAlerted(time())
            ->setLastAlertedKind(ModelHealthAlert::KIND_OFFLINE);

        $this->email->expects(self::once())->method('sendModelHealthAlert');
        $this->discord->expects(self::once())->method('notifyModelHealth');

        $voice = self::model(1, 'xAI', 'grok-voice-3.0', 'Grok Voice 3');
        $gemini = self::model(2, 'Google', 'gemini-2.5-pro', 'Gemini 2.5 Pro');
        $run = $this->evaluatorFor([
            'xAI' => ['grok-voice-3.0' => [$voice]],
            'Google' => ['gemini-2.5-pro' => [$gemini]],
        ], ['grok-4.5', 'gemini-2.5-flash'])->run();

        self::assertCount(1, $run->alertsRaised);
        self::assertSame(['Gemini 2.5 Pro'], $run->alertsRaised[0]->modelNames);
        self::assertSame([2], $run->alertsRaised[0]->modelIds);
        self::assertSame('Google', $run->alertsRaised[0]->provider);
        self::assertSame([], $run->alertsResolved);
        self::assertGreaterThan(0, $this->healthRows[2]->getLastAlerted());
    }

    public function testRecoveryDoesNotReopenTheSameModelTheSameDay(): void
    {
        $this->email->expects(self::exactly(2))->method('sendModelHealthAlert');
        $this->discord->expects(self::exactly(2))->method('notifyModelHealth');

        $voice = self::model(1, 'xAI', 'grok-voice-3.0', 'Grok Voice 3');
        $probe = new class implements ModelListProbeInterface {
            /** @var list<string> */
            public array $listed = ['grok-4.5'];

            public function supports(string $service): bool
            {
                return true;
            }

            public function probe(string $service): ProbeResult
            {
                return ProbeResult::ok($this->listed);
            }

            public function confirm(string $service, string $providerModelId): ModelProbeResult
            {
                return ModelProbeResult::Gone;
            }
        };

        $evaluator = $this->evaluatorFor(
            ['xAI' => ['grok-voice-3.0' => [$voice]]],
            ['grok-4.5'],
            $probe,
        );

        $down = $evaluator->run();
        self::assertCount(1, $down->alertsRaised);
        self::assertSame([], $down->alertsResolved);

        $probe->listed = ['grok-4.5', 'grok-voice-3.0'];
        $back = $evaluator->run();
        self::assertSame([], $back->alertsRaised);
        self::assertCount(1, $back->alertsResolved);
        self::assertSame(ModelHealthState::Online, $back->verdicts[0]->state);

        $probe->listed = ['grok-4.5'];
        $downAgain = $evaluator->run();
        self::assertSame([], $downAgain->alertsRaised, 'The same model must not page again the day it was already reported');
        self::assertSame([], $downAgain->alertsResolved);
        self::assertSame(ModelHealthState::Offline, $downAgain->verdicts[0]->state);
    }

    /**
     * A flaky provider that then rejects the key: the credential incident
     * (the one that pings everyone) goes out although the same models were
     * reported an hour ago, and the flaky incident is not declared over —
     * those models are worse, not recovered.
     */
    public function testARejectedKeyAfterAFlakyHourIsReportedWithoutAFalseAllClear(): void
    {
        $sent = [];
        $this->email->method('sendModelHealthAlert')->willReturnCallback(
            static function (ModelHealthAlert $alert, bool $resolved = false) use (&$sent): void {
                $sent[] = [$alert->kind, $resolved];
            }
        );

        $voice = self::model(1, 'xAI', 'grok-voice-3.0', 'Grok Voice 3');
        $probe = new class implements ModelListProbeInterface {
            public ProbeResult $next;

            public function supports(string $service): bool
            {
                return true;
            }

            public function probe(string $service): ProbeResult
            {
                return $this->next;
            }

            public function confirm(string $service, string $providerModelId): ModelProbeResult
            {
                return ModelProbeResult::Inconclusive;
            }
        };
        $evaluator = $this->evaluatorFor(['xAI' => ['grok-voice-3.0' => [$voice]]], [], $probe);

        $probe->next = ProbeResult::failed(FailureKind::Transient, 'xAI answered 503.');
        $flaky = $evaluator->run();
        self::assertSame(ModelHealthAlert::KIND_DEGRADED, $flaky->alertsRaised[0]->kind);

        $probe->next = ProbeResult::failed(FailureKind::Credential, 'xAI rejected the API key.');
        $rejected = $evaluator->run();
        self::assertCount(1, $rejected->alertsRaised);
        self::assertSame(ModelHealthAlert::KIND_CREDENTIAL, $rejected->alertsRaised[0]->kind);
        self::assertSame([], $rejected->alertsResolved, 'A model that got worse has not recovered');

        self::assertSame([
            [ModelHealthAlert::KIND_DEGRADED, false],
            [ModelHealthAlert::KIND_CREDENTIAL, false],
        ], $sent);

        $probe->next = ProbeResult::ok(['grok-voice-3.0']);
        $recovered = $evaluator->run();
        self::assertCount(1, $recovered->alertsResolved, 'Recovery after escalation sends one all-clear for the credential incident, not a duplicate for the superseded degraded one');
        self::assertSame(ModelHealthAlert::KIND_CREDENTIAL, $recovered->alertsResolved[0]->kind);
        self::assertSame([
            [ModelHealthAlert::KIND_DEGRADED, false],
            [ModelHealthAlert::KIND_CREDENTIAL, false],
            [ModelHealthAlert::KIND_CREDENTIAL, true],
        ], $sent);
    }

    /**
     * The reverse of a flaky hour that turns into a rejected key. A rejected
     * key, then one transient catalog miss, then the same rejected key again
     * is a single credential page. The transient minute must not clear the
     * recorded kind, and it must not be announced as a recovery.
     */
    public function testATransientMinuteDoesNotRePageARejectedKey(): void
    {
        $sent = [];
        $this->email->method('sendModelHealthAlert')->willReturnCallback(
            static function (ModelHealthAlert $alert, bool $resolved = false) use (&$sent): void {
                $sent[] = [$alert->kind, $resolved];
            }
        );

        $voice = self::model(1, 'xAI', 'grok-voice-3.0', 'Grok Voice 3');
        $probe = new class implements ModelListProbeInterface {
            public ProbeResult $next;

            public function supports(string $service): bool
            {
                return true;
            }

            public function probe(string $service): ProbeResult
            {
                return $this->next;
            }

            public function confirm(string $service, string $providerModelId): ModelProbeResult
            {
                return ModelProbeResult::Inconclusive;
            }
        };
        $evaluator = $this->evaluatorFor(['xAI' => ['grok-voice-3.0' => [$voice]]], [], $probe);

        $probe->next = ProbeResult::failed(FailureKind::Credential, 'xAI rejected the API key.');
        $rejected = $evaluator->run();
        self::assertSame(ModelHealthAlert::KIND_CREDENTIAL, $rejected->alertsRaised[0]->kind);

        $probe->next = ProbeResult::failed(FailureKind::Transient, 'Could not reach the provider API.');
        $blip = $evaluator->run();
        self::assertSame([], $blip->alertsRaised, 'A milder transient miss stays inside the quiet period');
        self::assertSame([], $blip->alertsResolved, 'The models are still failing, so the credential incident stays open');
        self::assertSame(ModelHealthAlert::KIND_CREDENTIAL, $this->healthRows[1]->getLastAlertedKind());

        $probe->next = ProbeResult::failed(FailureKind::Credential, 'xAI rejected the API key.');
        $again = $evaluator->run();
        self::assertSame([], $again->alertsRaised, 'The same rejected key must not page again inside the quiet period');
        self::assertSame([], $again->alertsResolved);

        self::assertSame([
            [ModelHealthAlert::KIND_CREDENTIAL, false],
        ], $sent);
    }

    public function testOutageWaitsForFiveConsecutiveChecksAndBriefFlapsNeverPage(): void
    {
        $sent = [];
        $this->email->method('sendModelHealthAlert')->willReturnCallback(
            static function (ModelHealthAlert $alert, bool $resolved = false) use (&$sent): void {
                $sent[] = [$alert->kind, $resolved];
            }
        );

        $model = self::model(1, 'anthropic', 'claude-sonnet-5', 'Claude Sonnet 5');
        $probe = new class implements ModelListProbeInterface {
            public ProbeResult $next;

            public function supports(string $service): bool
            {
                return true;
            }

            public function probe(string $service): ProbeResult
            {
                return $this->next;
            }

            public function confirm(string $service, string $providerModelId): ModelProbeResult
            {
                return ModelProbeResult::Inconclusive;
            }
        };

        // Pass null to exercise the shipped default of 5 consecutive failures.
        $evaluator = $this->evaluatorFor(['anthropic' => ['claude-sonnet-5' => [$model]]], [], $probe, consecutiveFailures: null);

        $probe->next = ProbeResult::failed(FailureKind::Credential, 'Provider catalog returned HTTP 401.');
        for ($i = 1; $i <= 4; ++$i) {
            $run = $evaluator->run();
            self::assertSame([], $run->alertsRaised, sprintf('Check %d below threshold must stay silent', $i));
            self::assertSame([], $run->alertsResolved);
            self::assertSame($i, $this->healthRows[1]->getConsecutiveFailures());
        }

        // One healthy check resets the streak and produces no resolved message.
        $probe->next = ProbeResult::ok(['claude-sonnet-5']);
        $healthy = $evaluator->run();
        self::assertSame([], $healthy->alertsRaised);
        self::assertSame([], $healthy->alertsResolved);
        self::assertSame(0, $this->healthRows[1]->getConsecutiveFailures());

        // Now fail 5 times in a row: only check 5 raises the incident.
        $probe->next = ProbeResult::failed(FailureKind::Credential, 'Provider catalog returned HTTP 401.');
        for ($i = 1; $i <= 4; ++$i) {
            $run = $evaluator->run();
            self::assertSame([], $run->alertsRaised);
        }

        $fifth = $evaluator->run();
        self::assertCount(1, $fifth->alertsRaised);
        self::assertSame(5, $this->healthRows[1]->getConsecutiveFailures());
        self::assertTrue($this->healthRows[1]->isAlertActive());

        // Recovery after a reported incident sends the all-clear and resets the latch.
        $probe->next = ProbeResult::ok(['claude-sonnet-5']);
        $recovered = $evaluator->run();
        self::assertCount(1, $recovered->alertsResolved);
        self::assertSame(0, $this->healthRows[1]->getConsecutiveFailures());
        self::assertFalse($this->healthRows[1]->isAlertActive());

        self::assertSame([
            [ModelHealthAlert::KIND_CREDENTIAL, false],
            [ModelHealthAlert::KIND_CREDENTIAL, true],
        ], $sent);
    }

    public function testUnrecoveredOutageNeverPagesAgainAfter24HoursUntilRecovered(): void
    {
        $sent = [];
        $this->email->method('sendModelHealthAlert')->willReturnCallback(
            static function (ModelHealthAlert $alert, bool $resolved = false) use (&$sent): void {
                $sent[] = [$alert->kind, $resolved];
            }
        );

        $model = self::model(1, 'trustedtokens', 'zai-org/GLM-5.3', 'GLM 5.3');
        $probe = new class implements ModelListProbeInterface {
            public ProbeResult $next;

            public function supports(string $service): bool
            {
                return true;
            }

            public function probe(string $service): ProbeResult
            {
                return $this->next;
            }

            public function confirm(string $service, string $providerModelId): ModelProbeResult
            {
                return ModelProbeResult::Inconclusive;
            }
        };

        $evaluator = $this->evaluatorFor(['trustedtokens' => ['zai-org/GLM-5.3' => [$model]]], [], $probe, consecutiveFailures: 1);

        $probe->next = ProbeResult::failed(FailureKind::Credential, 'Provider catalog returned HTTP 403.');
        $first = $evaluator->run();
        self::assertCount(1, $first->alertsRaised);

        // Two days later, the key is still broken: must NOT page again.
        $this->healthRows[1]->setLastAlerted(time() - (2 * 86400));
        $stillDown = $evaluator->run();
        self::assertSame([], $stillDown->alertsRaised);
        self::assertSame([], $stillDown->alertsResolved);

        // Recover after a multi-day outage: an immediate relapse stays inside
        // the post-recovery quiet window instead of re-paging right away.
        $probe->next = ProbeResult::ok(['zai-org/glm-5.3']);
        $recovered = $evaluator->run();
        self::assertCount(1, $recovered->alertsResolved);

        $probe->next = ProbeResult::failed(FailureKind::Credential, 'Provider catalog returned HTTP 403.');
        $immediateRelapse = $evaluator->run();
        self::assertSame([], $immediateRelapse->alertsRaised, 'Quiet period after recovery must hold even when the outage lasted multiple days');

        $this->healthRows[1]->setLastAlerted(time() - (2 * 86400));
        $newOutage = $evaluator->run();
        self::assertCount(1, $newOutage->alertsRaised);

        self::assertSame([
            [ModelHealthAlert::KIND_CREDENTIAL, false],
            [ModelHealthAlert::KIND_CREDENTIAL, true],
            [ModelHealthAlert::KIND_CREDENTIAL, false],
        ], $sent);
    }

    public function testRateLimitedCatalogProbeDoesNotFalseResolveAnOpenIncident(): void
    {
        $model = self::model(1, 'cerebras', 'qwen-3.8-27b', 'Qwen 3.8 27B');
        $probe = new class implements ModelListProbeInterface {
            public ProbeResult $next;

            public function supports(string $service): bool
            {
                return true;
            }

            public function probe(string $service): ProbeResult
            {
                return $this->next;
            }

            public function confirm(string $service, string $providerModelId): ModelProbeResult
            {
                return ModelProbeResult::Inconclusive;
            }
        };

        $evaluator = $this->evaluatorFor(['cerebras' => ['qwen-3.8-27b' => [$model]]], [], $probe, consecutiveFailures: 1);

        $probe->next = ProbeResult::failed(FailureKind::Transient, 'Provider catalog returned HTTP 503.');
        $down = $evaluator->run();
        self::assertCount(1, $down->alertsRaised);

        // Next check gets HTTP 429 on /models -> reachable (inconclusive listing, Unknown state).
        $probe->next = ProbeResult::reachable('Provider rate-limited the catalog check (HTTP 429); credentials accepted.');
        $rateLimited = $evaluator->run();
        self::assertSame(ModelHealthState::Unknown, $rateLimited->verdicts[0]->state);
        self::assertSame([], $rateLimited->alertsResolved, 'An unknown state during rate limiting must not announce recovery');

        // Once the catalog lists the model again, the all-clear goes out.
        $probe->next = ProbeResult::ok(['qwen-3.8-27b']);
        $back = $evaluator->run();
        self::assertCount(1, $back->alertsResolved);
    }

    public function testRecoveryStillSendsAllClearWhenRedisLostTheOpenIncident(): void
    {
        $resolved = [];
        $this->email->method('sendModelHealthAlert')->willReturnCallback(
            static function (ModelHealthAlert $alert, bool $isResolved = false) use (&$resolved): void {
                if ($isResolved) {
                    $resolved[] = $alert;
                }
            }
        );

        $model = self::model(1, 'anthropic', 'claude-sonnet-5', 'Claude Sonnet 5');
        $probe = new class implements ModelListProbeInterface {
            public ProbeResult $next;

            public function supports(string $service): bool
            {
                return true;
            }

            public function probe(string $service): ProbeResult
            {
                return $this->next;
            }

            public function confirm(string $service, string $providerModelId): ModelProbeResult
            {
                return ModelProbeResult::Inconclusive;
            }
        };

        $evaluator = $this->evaluatorFor(['anthropic' => ['claude-sonnet-5' => [$model]]], [], $probe, consecutiveFailures: 1);

        $probe->next = ProbeResult::failed(FailureKind::Credential, 'Provider catalog returned HTTP 401.');
        self::assertCount(1, $evaluator->run()->alertsRaised);
        self::assertTrue($this->healthRows[1]->isAlertActive());

        // Simulate Redis restart or an outage outliving OPEN_TTL_SECONDS (7 days).
        $this->alertCache->clear();

        $probe->next = ProbeResult::ok(['claude-sonnet-5']);
        $recovered = $evaluator->run();
        self::assertCount(1, $recovered->alertsResolved);
        self::assertSame(['Claude Sonnet 5'], $resolved[0]->modelNames);
        self::assertFalse($this->healthRows[1]->isAlertActive());
    }

    public function testRateLimitedCatalogWithNoisyFailedCallsDoesNotFalselyMarkModelOnlineOrDropPermanentOffline(): void
    {
        $model = self::model(1, 'Groq', 'llama-3.3-70b-versatile', 'Llama 3.3 70B');
        $probe = new class implements ModelListProbeInterface {
            public ProbeResult $next;

            public function supports(string $service): bool
            {
                return true;
            }

            public function probe(string $service): ProbeResult
            {
                return $this->next;
            }

            public function confirm(string $service, string $providerModelId): ModelProbeResult
            {
                return ModelProbeResult::Gone;
            }
        };

        $recorderCache = new ArrayAdapter();
        $evaluator = $this->evaluatorFor(['Groq' => ['llama-3.3-70b-versatile' => [$model]]], [], $probe, consecutiveFailures: 5, recorderCache: $recorderCache);

        // Run 1: provider confirms llama-3.3-70b-versatile is Gone -> Offline + Permanent (streak 1).
        $probe->next = ProbeResult::ok(['openai/gpt-oss-120b']);
        $first = $evaluator->run();
        self::assertSame(ModelHealthState::Offline, $first->verdicts[0]->state);
        self::assertSame(FailureKind::Permanent, $first->verdicts[0]->kind);
        self::assertSame(1, $this->healthRows[1]->getConsecutiveFailures());

        // Two failed real calls (< MIN_SAMPLE_SIZE = 5) plus a 429 on /models:
        // must keep Offline + Permanent for live routing and must NOT advance or reset the streak.
        $configRepo = $this->createStub(ConfigRepository::class);
        $modelRepo = $this->createStub(ModelRepository::class);
        $modelRepo->method('findIdByServiceProviderIdAndTag')->willReturn(1);
        $recorder = new ModelHealthRecorder(
            $recorderCache,
            new ModelHealthConfig($configRepo),
            new FailureClassifier(),
            $modelRepo,
            $this->createStub(UsageFailureLogger::class),
            new NullLogger(),
        );
        $recorder->recordFailure('chat', 'Groq', 'llama-3.3-70b-versatile', new \RuntimeException('HTTP 500 upstream error'));
        $recorder->recordFailure('chat', 'Groq', 'llama-3.3-70b-versatile', new \RuntimeException('HTTP 500 upstream error'));
        self::assertSame(2, $recorder->snapshot(1)->total());

        $probe->next = ProbeResult::reachable('Provider rate-limited the catalog check (HTTP 429); skipping catalog check for this run.');
        $second = $evaluator->run();
        self::assertSame(ModelHealthState::Offline, $second->verdicts[0]->state);
        self::assertSame(FailureKind::Permanent, $second->verdicts[0]->kind);
        self::assertSame(1, $this->healthRows[1]->getConsecutiveFailures());

        // Same 2 failed calls without a prior Permanent verdict must stay Unknown, never Online.
        unset($this->healthRows[1]);
        $third = $evaluator->run();
        self::assertSame(ModelHealthState::Unknown, $third->verdicts[0]->state);
    }

    public function testOperatorSwitchedOffModelDoesNotAccumulateFailureStreak(): void
    {
        $model = self::model(1, 'xAI', 'grok-old', 'Grok Old');
        $model->setActive(0);

        $evaluator = $this->evaluatorFor(['xAI' => ['grok-old' => [$model]]], ['grok-4.5'], consecutiveFailures: 5);
        for ($i = 0; $i < 6; ++$i) {
            $run = $evaluator->run();
            self::assertSame([], $run->alertsRaised);
        }

        self::assertSame(0, $this->healthRows[1]->getConsecutiveFailures());

        // Re-enabling the model starts fresh at streak 1, not an instant alert.
        $model->setActive(1);
        $reenabledRun = $evaluator->run();
        self::assertSame([], $reenabledRun->alertsRaised);
        self::assertSame(1, $this->healthRows[1]->getConsecutiveFailures());
    }

    /**
     * @param array<string, array<string, list<Model>>> $catalog service => provider id => rows
     * @param list<string>                              $listed
     */
    private function evaluatorFor(
        array $catalog,
        array $listed,
        ?ModelListProbeInterface $probe = null,
        ?int $consecutiveFailures = 1,
        ?ArrayAdapter $recorderCache = null,
    ): ModelHealthEvaluator {
        $probe ??= new class($listed) implements ModelListProbeInterface {
            /** @param list<string> $listed */
            public function __construct(private readonly array $listed)
            {
            }

            public function supports(string $service): bool
            {
                return true;
            }

            public function probe(string $service): ProbeResult
            {
                return ProbeResult::ok($this->listed);
            }

            public function confirm(string $service, string $providerModelId): ModelProbeResult
            {
                return ModelProbeResult::Gone;
            }
        };

        $models = $this->createStub(ModelRepository::class);
        $models->method('findAllServices')->willReturn(array_keys($catalog));
        $models->method('findByServiceIndexedByProviderId')->willReturnCallback(
            static fn (string $service): array => $catalog[$service] ?? [],
        );

        $configRepository = $this->createStub(ConfigRepository::class);
        $configRepository->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => 'CONSECUTIVE_FAILURES' === $setting && null !== $consecutiveFailures
                ? (string) $consecutiveFailures
                : null,
        );
        $config = new ModelHealthConfig($configRepository);

        $health = $this->createStub(ModelHealthRepository::class);
        $health->method('findIndexedByModelId')->willReturnCallback(function (array $ids = []): array {
            if ([] === $ids) {
                return $this->healthRows;
            }

            $found = [];
            foreach ($ids as $id) {
                $id = (int) $id;
                if (isset($this->healthRows[$id])) {
                    $found[$id] = $this->healthRows[$id];
                }
            }

            return $found;
        });
        $health->method('findOrCreate')->willReturnCallback(function (int $id): ModelHealth {
            return $this->healthRows[$id] ??= (new ModelHealth())->setModelId($id);
        });
        $health->method('stampAlerted')->willReturnCallback(function (array $ids, string $kind, int $at, int $quietForSeconds = 0): void {
            foreach ($ids as $id) {
                $this->healthRows[$id] ??= (new ModelHealth())->setModelId($id);
                $row = $this->healthRows[$id];
                $wasActive = $row->isAlertActive();
                $row->setAlertActive(true);
                $last = $row->getLastAlerted();
                $lastKind = $row->getLastAlertedKind();
                $insideWindow = $quietForSeconds > 0 && ($at - $last) < $quietForSeconds;
                if ($last > 0
                    && null !== $lastKind
                    && ($wasActive || $insideWindow)
                    && ModelHealthAlert::severity($kind) < ModelHealthAlert::severity($lastKind)) {
                    continue;
                }
                $row->setLastAlerted($at)->setLastAlertedKind($kind);
            }
        });
        $health->method('clearAlertActive')->willReturnCallback(function (array $ids, ?int $at = null): void {
            $now = $at ?? time();
            foreach ($ids as $id) {
                if (isset($this->healthRows[$id])) {
                    $this->healthRows[$id]->clearActiveAlert($now);
                }
            }
        });

        $alerter = new ModelHealthAlerter(
            $this->alertCache,
            $health,
            $config,
            $this->email,
            $this->discord,
            new NullLogger(),
        );

        return new ModelHealthEvaluator(
            $models,
            $health,
            new ModelListProbeRegistry([$probe]),
            new ModelHealthRecorder(
                $recorderCache ?? new ArrayAdapter(),
                $config,
                new FailureClassifier(),
                $models,
                $this->createStub(UsageFailureLogger::class),
                new NullLogger(),
            ),
            $config,
            $alerter,
            new ModelAutoDisabler($config, new NullLogger()),
            $this->createStub(EntityManagerInterface::class),
            new ArrayAdapter(),
            new ProviderDisplayNames($this->createStub(ProviderRegistry::class)),
            new NullLogger(),
        );
    }

    private static function model(int $id, string $service, string $providerId, string $name): Model
    {
        $model = new Model();
        $model->setService($service)
            ->setProviderId($providerId)
            ->setName($name)
            ->setTag('chat');

        $reflection = new \ReflectionProperty(Model::class, 'id');
        $reflection->setValue($model, $id);

        return $model;
    }
}
