<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Health;

use App\AI\Health\FailureClassifier;
use App\AI\Health\FailureKind;
use App\AI\Health\ModelAutoDisabler;
use App\AI\Health\ModelHealthAlerter;
use App\AI\Health\ModelHealthConfig;
use App\AI\Health\ModelHealthCounters;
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
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Locks the rule that decides whether a model is declared retired.
 *
 * Both scenarios below are real, and both were verified against the live APIs
 * with this installation's own keys:
 *
 *   - Google omits `imagen-4.0-generate-001` from `models.list` while
 *     `GET /v1beta/models/imagen-4.0-generate-001` answers 200. It is alive.
 *   - Groq dropped `llama-3.3-70b-versatile` from `/v1/models` and answers
 *     404 for it. It is gone (ModelCatalog::RETIREMENTS, 2026-08-19).
 *
 * A listing-only verdict cannot tell these apart, and an earlier capability
 * heuristic condemned the three working Imagen models. Only the provider's
 * answer about the exact model id decides now.
 *
 * That answer is only as good as the address asked: xAI's `grok-tts` and
 * `grok-stt` name endpoints and are no model ids, answer 404 there and
 * serve. ProviderModelInventoryTest covers the checks such names have.
 */
final class ModelHealthEvaluatorRetirementTest extends TestCase
{
    /** The probe handed to the most recent evaluator, for counting requests. */
    private object $lastProbe;

    /**
     * @param Model|list<Model>               $catalog       one model or every model of the service
     * @param array<string, ModelProbeResult> $confirmations provider model id => what the provider says
     * @param list<string>                    $listed        model ids the bulk listing returns
     * @param array<int, ModelHealth>         $healthByModel stored health rows, by model id
     * @param ArrayAdapter|null               $calls         where the calls of the current window are counted
     * @param ProbeResult|null                $listing       what the listing answers instead of $listed, for a list that could not be read
     */
    private function evaluatorFor(Model|array $catalog, array $listed, array $confirmations, bool $authoritative = false, array $healthByModel = [], ?ArrayAdapter $calls = null, ?ProbeResult $listing = null): ModelHealthEvaluator
    {
        $rows = $catalog instanceof Model ? [$catalog] : $catalog;
        $indexed = [];
        foreach ($rows as $model) {
            // Lowercased, as ModelRepository::findByServiceIndexedByProviderId() keys it.
            $indexed[mb_strtolower($model->getProviderId())][] = $model;
        }

        $probe = new class($listed, $confirmations, $authoritative) implements ModelListProbeInterface {
            public int $confirmCalls = 0;

            /** @var list<string> */
            public array $confirmedIds = [];

            public ?ModelProbeResult $override = null;

            public ?ProbeResult $listing = null;

            /**
             * @param list<string>                    $listed
             * @param array<string, ModelProbeResult> $confirmations
             */
            public function __construct(
                private readonly array $listed,
                private readonly array $confirmations,
                private readonly bool $authoritative,
            ) {
            }

            public function supports(string $service): bool
            {
                return true;
            }

            public function probe(string $service): ProbeResult
            {
                return $this->listing ?? ProbeResult::ok($this->listed, listingAuthoritative: $this->authoritative);
            }

            public function confirm(string $service, string $providerModelId): ModelProbeResult
            {
                ++$this->confirmCalls;
                $this->confirmedIds[] = $providerModelId;

                return $this->override ?? $this->confirmations[$providerModelId] ?? ModelProbeResult::Inconclusive;
            }
        };

        $probe->listing = $listing;
        $this->lastProbe = $probe;

        $configRepository = $this->createStub(ConfigRepository::class);
        $configRepository->method('getValue')->willReturnCallback(
            static fn (int $owner, string $group, string $setting): ?string => 'CONSECUTIVE_FAILURES' === $setting ? '1' : null,
        );
        $config = new ModelHealthConfig($configRepository);

        $models = $this->createMock(ModelRepository::class);
        $models->method('findAllServices')->willReturn([$rows[0]->getService()]);
        $models->method('findByServiceIndexedByProviderId')->willReturn($indexed);

        $recorder = new ModelHealthRecorder(
            $calls ?? new ArrayAdapter(),
            $config,
            new FailureClassifier(),
            $models,
            $this->createMock(UsageFailureLogger::class),
            new NullLogger(),
        );

        $health = $this->createStub(ModelHealthRepository::class);
        $health->method('findIndexedByModelId')->willReturn([]);

        $alerter = new ModelHealthAlerter(
            new ArrayAdapter(),
            $health,
            $config,
            $this->createMock(InternalEmailService::class),
            $this->createMock(DiscordNotificationService::class),
            new NullLogger(),
        );

        $healthRepository = $this->createStub(ModelHealthRepository::class);
        $healthRepository->method('findIndexedByModelId')->willReturn($healthByModel);

        return new ModelHealthEvaluator(
            $models,
            $healthRepository,
            new ModelListProbeRegistry([$probe]),
            $recorder,
            $config,
            $alerter,
            new ModelAutoDisabler($config, new NullLogger()),
            $this->createMock(EntityManagerInterface::class),
            new ArrayAdapter(),
            new ProviderDisplayNames($this->createStub(ProviderRegistry::class)),
            new NullLogger(),
        );
    }

    /** The calls of the current window for one model, as the providers' callers record them. */
    private function callsOf(int $modelId, int $succeeded, int $failed): ArrayAdapter
    {
        $calls = new ArrayAdapter();
        $models = $this->createStub(ModelRepository::class);
        $models->method('findIdByServiceProviderIdAndTag')->willReturn($modelId);
        $recorder = new ModelHealthRecorder(
            $calls,
            new ModelHealthConfig($this->createStub(ConfigRepository::class)),
            new FailureClassifier(),
            $models,
            $this->createStub(UsageFailureLogger::class),
            new NullLogger(),
        );
        for ($i = 0; $i < $failed; ++$i) {
            $recorder->recordFailure('chat', 'Groq', 'llama-3.3-70b-versatile', new \RuntimeException('HTTP 500 upstream error'));
        }
        for ($i = 0; $i < $succeeded; ++$i) {
            $recorder->recordSuccess('chat', 'Groq', 'llama-3.3-70b-versatile');
        }
        self::assertSame($succeeded + $failed, $recorder->snapshot($modelId)->total());

        return $calls;
    }

    /** The health row of a model whose retirement the provider confirmed on an earlier run. */
    private static function confirmedGone(int $modelId): ModelHealth
    {
        return (new ModelHealth())->setModelId($modelId)
            ->setState(ModelHealthState::Offline)
            ->setKind(FailureKind::Permanent->value)
            ->setSource(ModelHealth::SOURCE_PROBE)
            ->setMessage('Groq no longer serves this model.');
    }

    private static function model(int $id, string $service, string $providerId, string $tag): Model
    {
        $model = new Model();
        $model->setService($service)
            ->setProviderId($providerId)
            ->setName($providerId)
            ->setTag($tag);

        $reflection = new \ReflectionProperty(Model::class, 'id');
        $reflection->setValue($model, $id);

        return $model;
    }

    public function testAModelTheProviderStillServesSurvivesBeingMissingFromTheListing(): void
    {
        // Google's models.list carries gemini-2.5-flash-image but not Imagen.
        $imagen = self::model(115, 'Google', 'imagen-4.0-generate-001', 'text2pic');

        $run = $this->evaluatorFor(
            $imagen,
            ['gemini-2.5-flash-image', 'gemini-2.5-pro'],
            ['imagen-4.0-generate-001' => ModelProbeResult::Alive],
        )->run(dryRun: true);

        $verdict = $run->verdicts[0];
        self::assertSame(ModelHealthState::Online, $verdict->state, 'A model the provider answers 200 for must never be reported as retired');
        self::assertFalse($verdict->safeToDisable);
        self::assertSame([], $run->alertsRaised);
    }

    public function testAModelTheProviderRejectsIsRetiredAndActionable(): void
    {
        // The listing no longer names the model, as in the Imagen case
        // above. The 404 on the model itself is what separates the two.
        $dropped = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');

        $run = $this->evaluatorFor(
            $dropped,
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Gone],
        )->run(dryRun: true);

        $verdict = $run->verdicts[0];
        self::assertSame(ModelHealthState::Offline, $verdict->state);
        self::assertSame(FailureKind::Permanent, $verdict->kind);
        self::assertTrue($verdict->safeToDisable);
        self::assertCount(1, $run->alertsRaised);
    }

    /**
     * The repository indexes the rows by the lowercased id. The provider is
     * asked about the id as the row stores it: the HuggingFace router answers
     * `moonshotai/kimi-k2.5` with "model not found" and `moonshotai/Kimi-K2.5`
     * with its partners, and only the second answer says anything about the pin.
     */
    public function testTheProviderIsAskedAboutTheIdAsTheRowStoresIt(): void
    {
        $chat = self::model(106, 'HuggingFace', 'moonshotai/Kimi-K2.5:deepinfra', 'chat');
        $vision = self::model(107, 'HuggingFace', 'moonshotai/Kimi-K2.5:deepinfra', 'pic2text');

        $evaluator = $this->evaluatorFor(
            [$chat, $vision],
            ['moonshotai/kimi-k2.6:deepinfra'],
            ['moonshotai/Kimi-K2.5:deepinfra' => ModelProbeResult::Gone],
        );
        $run = $evaluator->run(dryRun: true);
        $evaluator->run(dryRun: true);

        self::assertSame(['moonshotai/Kimi-K2.5:deepinfra'], $this->lastProbe->confirmedIds, 'one question for both rows, and the answer is remembered');
        self::assertCount(2, $run->verdicts);
        foreach ($run->verdicts as $verdict) {
            self::assertSame(ModelHealthState::Offline, $verdict->state);
            self::assertSame(FailureKind::Permanent, $verdict->kind);
        }
    }

    public function testAListedIdIsMatchedWhateverItsCase(): void
    {
        $model = self::model(108, 'HuggingFace', 'moonshotai/Kimi-K2.6:deepinfra', 'chat');

        $run = $this->evaluatorFor($model, ['moonshotai/kimi-k2.6:deepinfra'], [])->run(dryRun: true);

        self::assertSame(ModelHealthState::Online, $run->verdicts[0]->state);
        self::assertSame(0, $this->lastProbe->confirmCalls);
    }

    /**
     * The dangerous middle ground. A rate-limited or unauthorised confirmation
     * says nothing about the model, and reporting it as retired would route
     * users away from something that very likely works.
     */
    public function testAnInconclusiveConfirmationNeverRetiresAModel(): void
    {
        $model = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');

        $run = $this->evaluatorFor(
            $model,
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Inconclusive],
        )->run(dryRun: true);

        $verdict = $run->verdicts[0];
        self::assertSame(ModelHealthState::Unknown, $verdict->state);
        self::assertNull($verdict->kind);
        self::assertFalse($verdict->safeToDisable);
        self::assertSame([], $run->alertsRaised);
    }

    /**
     * The provider confirmed on an earlier run that the model is gone. Now the
     * remembered answer has run out and the confirmation is rate limited. That
     * is no recovery: Unknown would send traffic to a dead model until the
     * provider answers again.
     */
    public function testAnInconclusiveConfirmationKeepsARetirementTheProviderConfirmedBefore(): void
    {
        $model = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');
        $confirmedGone = (new ModelHealth())->setModelId(9)
            ->setState(ModelHealthState::Offline)
            ->setKind(FailureKind::Permanent->value)
            ->setSource(ModelHealth::SOURCE_PROBE)
            ->setMessage('Groq no longer serves this model.');

        $run = $this->evaluatorFor(
            $model,
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Inconclusive],
            healthByModel: [9 => $confirmedGone],
        )->run(dryRun: true);

        $verdict = $run->verdicts[0];
        self::assertSame(ModelHealthState::Offline, $verdict->state);
        self::assertSame(FailureKind::Permanent, $verdict->kind);
        self::assertSame('Groq no longer serves this model.', $verdict->message);
        // Not confirmed on this run: nothing new to switch off.
        self::assertFalse($verdict->safeToDisable);
    }

    /** What the provider says counts again as soon as it says something. */
    public function testAConfirmationThatAnswersAgainEndsAKeptRetirement(): void
    {
        $model = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');
        $confirmedGone = (new ModelHealth())->setModelId(9)
            ->setState(ModelHealthState::Offline)
            ->setKind(FailureKind::Permanent->value)
            ->setSource(ModelHealth::SOURCE_PROBE);

        $run = $this->evaluatorFor(
            $model,
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Alive],
            healthByModel: [9 => $confirmedGone],
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Online, $run->verdicts[0]->state);
    }

    /** An Offline verdict that came from failing calls is no confirmed retirement: it is not kept this way. */
    public function testAnInconclusiveConfirmationKeepsNoVerdictThatCameFromTraffic(): void
    {
        $model = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');
        $fromTraffic = (new ModelHealth())->setModelId(9)
            ->setState(ModelHealthState::Offline)
            ->setKind(FailureKind::Permanent->value)
            ->setSource(ModelHealth::SOURCE_TRAFFIC);

        $run = $this->evaluatorFor(
            $model,
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Inconclusive],
            healthByModel: [9 => $fromTraffic],
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Unknown, $run->verdicts[0]->state);
    }

    /**
     * The check runs every few minutes; a model that the provider already
     * rejected must not be re-asked on every single run. Without this, six
     * retired models cost several hundred pointless requests a day.
     */
    public function testASettledAnswerIsReusedInsteadOfReprobed(): void
    {
        $model = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');

        $evaluator = $this->evaluatorFor($model, ['openai/gpt-oss-120b'], ['llama-3.3-70b-versatile' => ModelProbeResult::Gone]);
        $evaluator->run(dryRun: true);
        $evaluator->run(dryRun: true);
        $third = $evaluator->run(dryRun: true);

        self::assertSame(1, $this->lastProbe->confirmCalls);
        self::assertSame(ModelHealthState::Offline, $third->verdicts[0]->state, 'The remembered verdict must survive, not decay into unknown');
    }

    /**
     * An inconclusive answer is the one thing that must NOT be remembered:
     * caching a rate limit would turn a five-minute hiccup into an hour-long
     * blind spot on the status page.
     */
    public function testAnInconclusiveAnswerIsNotRemembered(): void
    {
        $model = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');

        $evaluator = $this->evaluatorFor($model, ['openai/gpt-oss-120b'], ['llama-3.3-70b-versatile' => ModelProbeResult::Inconclusive]);
        $evaluator->run(dryRun: true);
        $evaluator->run(dryRun: true);

        self::assertSame(2, $this->lastProbe->confirmCalls);
    }

    /**
     * A remembered "gone" must not outlive the button an operator just pressed.
     * The scheduled check still reuses the answer; only a fresh confirmation
     * asks again and replaces the stored verdict.
     */
    public function testAFreshConfirmationReplacesACachedVerdict(): void
    {
        $model = self::model(394, 'xAI', 'grok-voice-3.0', 'voice2voice');
        $evaluator = $this->evaluatorFor($model, ['grok-4.5'], ['grok-voice-3.0' => ModelProbeResult::Gone]);

        $first = $evaluator->run(dryRun: true);
        self::assertSame(ModelHealthState::Offline, $first->verdicts[0]->state);

        $this->lastProbe->override = ModelProbeResult::Alive;
        $cached = $evaluator->run(dryRun: true);
        self::assertSame(ModelHealthState::Offline, $cached->verdicts[0]->state);
        self::assertSame(1, $this->lastProbe->confirmCalls);

        $fresh = $evaluator->run(dryRun: true, freshConfirmations: true);
        self::assertSame(2, $this->lastProbe->confirmCalls);
        self::assertSame(ModelHealthState::Online, $fresh->verdicts[0]->state);
        self::assertFalse($fresh->verdicts[0]->safeToDisable);
    }

    /**
     * The provider serves the model again. The calls in the window failed
     * while it did not, and routing sent it none since: judged on them, the
     * model stayed offline for up to half an hour more (#4147, item 10).
     */
    public function testAModelTheProviderServesAgainIsNotKeptOfflineByTheCallsThatFailedWhileItWasGone(): void
    {
        $calls = $this->callsOf(9, succeeded: 0, failed: 6);
        $evaluator = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Alive],
            healthByModel: [9 => self::confirmedGone(9)],
            calls: $calls,
        );

        $looked = $evaluator->run(dryRun: true);

        self::assertSame(ModelHealthState::Online, $looked->verdicts[0]->state);
        self::assertSame(ModelHealth::SOURCE_PROBE, $looked->verdicts[0]->source);
        self::assertSame(6, $this->windowOf($calls, 9)->total(), 'a dry run changes nothing');

        $ran = $evaluator->run();

        self::assertSame(ModelHealthState::Online, $ran->verdicts[0]->state);
        self::assertTrue($this->windowOf($calls, 9)->isEmpty(), 'the next run does not read those calls either');
    }

    /** The same when the model is back in the provider's list. */
    public function testAModelBackInTheListIsNotKeptOfflineByTheCallsThatFailedWhileItWasGone(): void
    {
        $run = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            ['openai/gpt-oss-120b', 'llama-3.3-70b-versatile'],
            [],
            healthByModel: [9 => self::confirmedGone(9)],
            calls: $this->callsOf(9, succeeded: 0, failed: 6),
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Online, $run->verdicts[0]->state);
        self::assertSame(0, $this->lastProbe->confirmCalls);
    }

    /** A model that fails although the provider has listed it all along is judged by its calls, as before. */
    public function testFailingCallsOfAModelThatWasNeverRetiredStillCount(): void
    {
        $failing = (new ModelHealth())->setModelId(9)
            ->setState(ModelHealthState::Offline)
            ->setKind(FailureKind::Permanent->value)
            ->setSource(ModelHealth::SOURCE_TRAFFIC);
        $calls = $this->callsOf(9, succeeded: 0, failed: 6);

        $run = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            ['llama-3.3-70b-versatile'],
            [],
            healthByModel: [9 => $failing],
            calls: $calls,
        )->run();

        self::assertNotSame(ModelHealthState::Online, $run->verdicts[0]->state);
        self::assertSame(ModelHealth::SOURCE_TRAFFIC, $run->verdicts[0]->source);
        self::assertSame(6, $this->windowOf($calls, 9)->total());
    }

    /** What the window of one model holds now. */
    private function windowOf(ArrayAdapter $calls, int $modelId): ModelHealthCounters
    {
        return (new ModelHealthRecorder(
            $calls,
            new ModelHealthConfig($this->createStub(ConfigRepository::class)),
            new FailureClassifier(),
            $this->createStub(ModelRepository::class),
            $this->createStub(UsageFailureLogger::class),
            new NullLogger(),
        ))->snapshot($modelId);
    }

    /**
     * Calls to a model the provider retired fail, and a window full of them is
     * no word of the provider. Counted as traffic they would turn the
     * retirement into a passing fault, and routing avoids only the retirement.
     */
    public function testCallsThatFailedDoNotEndAKeptRetirement(): void
    {
        $run = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Inconclusive],
            healthByModel: [9 => self::confirmedGone(9)],
            calls: $this->callsOf(9, succeeded: 0, failed: 6),
        )->run(dryRun: true);

        $verdict = $run->verdicts[0];
        self::assertSame(ModelHealthState::Offline, $verdict->state);
        self::assertSame(FailureKind::Permanent, $verdict->kind);
        self::assertSame(ModelHealth::SOURCE_PROBE, $verdict->source);
        self::assertSame('Groq no longer serves this model.', $verdict->message);
    }

    /** Half of the calls failing is the rate at which a model counts as faulty: no recovery either. */
    public function testAWindowAtTheErrorRateDoesNotEndAKeptRetirement(): void
    {
        $run = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Inconclusive],
            healthByModel: [9 => self::confirmedGone(9)],
            calls: $this->callsOf(9, succeeded: 3, failed: 3),
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Offline, $run->verdicts[0]->state);
        self::assertSame(FailureKind::Permanent, $run->verdicts[0]->kind);
    }

    /** Enough calls of which enough went through speak for the model: it is served again. */
    public function testCallsThatWentThroughEndAKeptRetirement(): void
    {
        $run = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Inconclusive],
            healthByModel: [9 => self::confirmedGone(9)],
            calls: $this->callsOf(9, succeeded: 5, failed: 1),
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Online, $run->verdicts[0]->state);
        self::assertSame(ModelHealth::SOURCE_TRAFFIC, $run->verdicts[0]->source);
    }

    /** A few calls that went through are noise, as they are for every other verdict. */
    public function testTooFewCallsThatWentThroughDoNotEndAKeptRetirement(): void
    {
        $run = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Inconclusive],
            healthByModel: [9 => self::confirmedGone(9)],
            calls: $this->callsOf(9, succeeded: 4, failed: 0),
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Offline, $run->verdicts[0]->state);
        self::assertSame(FailureKind::Permanent, $run->verdicts[0]->kind);
    }

    /**
     * A list that could not be read, or came back empty, says nothing about
     * any model, and the provider is not asked on such a run. Calls to the
     * retired model fail meanwhile: enough of them must not turn the
     * retirement into a passing fault, which routing does not avoid.
     */
    public function testCallsThatFailedDoNotEndAKeptRetirementWhenTheListCouldNotBeRead(): void
    {
        $run = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            [],
            [],
            healthByModel: [9 => self::confirmedGone(9)],
            calls: $this->callsOf(9, succeeded: 0, failed: 6),
            listing: ProbeResult::reachable('Credentials accepted; the list of served models could not be read: HTTP 503'),
        )->run(dryRun: true);

        $verdict = $run->verdicts[0];
        self::assertSame(ModelHealthState::Offline, $verdict->state);
        self::assertSame(FailureKind::Permanent, $verdict->kind);
        self::assertSame(ModelHealth::SOURCE_PROBE, $verdict->source);
        self::assertSame('Groq no longer serves this model.', $verdict->message);
        self::assertSame(0, $this->lastProbe->confirmCalls, 'without a listing the provider is not asked about single models');
    }

    /** Without a list, calls that went through are still the word that the model is served again. */
    public function testCallsThatWentThroughEndAKeptRetirementWhenTheListCouldNotBeRead(): void
    {
        $run = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            [],
            [],
            healthByModel: [9 => self::confirmedGone(9)],
            calls: $this->callsOf(9, succeeded: 5, failed: 1),
            listing: ProbeResult::reachable('Credentials accepted; the list of served models could not be read: HTTP 503'),
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Online, $run->verdicts[0]->state);
        self::assertSame(ModelHealth::SOURCE_TRAFFIC, $run->verdicts[0]->source);
    }

    /** No retirement on record: failed calls are counted as for every other model, list or no list. */
    public function testFailedCallsAreAFaultWhenTheListCouldNotBeReadAndNothingWasRetired(): void
    {
        $run = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            [],
            [],
            calls: $this->callsOf(9, succeeded: 0, failed: 6),
            listing: ProbeResult::reachable('Credentials accepted; the list of served models could not be read: HTTP 503'),
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Degraded, $run->verdicts[0]->state);
        self::assertSame(ModelHealth::SOURCE_TRAFFIC, $run->verdicts[0]->source);
    }

    /** Without a list and without calls nothing is known, and nothing was retired: the run says so. */
    public function testAnUnreadableListWithoutCallsLeavesAnUnretiredModelUnknown(): void
    {
        $run = $this->evaluatorFor(
            self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat'),
            [],
            [],
            listing: ProbeResult::reachable('Credentials accepted; the list of served models could not be read: HTTP 503'),
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Unknown, $run->verdicts[0]->state);
        self::assertSame('Credentials accepted; the list of served models could not be read: HTTP 503', $run->verdicts[0]->message);
    }

    /**
     * Ollama lists every pulled model in one namespace, so absence is already
     * the answer and must not cost an extra request per model.
     */
    public function testAnAuthoritativeListingRetiresWithoutAskingAgain(): void
    {
        $model = self::model(7, 'Ollama', 'llama3', 'chat');

        $evaluator = $this->evaluatorFor($model, ['mistral'], [], authoritative: true);
        $run = $evaluator->run(dryRun: true);

        self::assertSame(ModelHealthState::Offline, $run->verdicts[0]->state);
        self::assertTrue($run->verdicts[0]->safeToDisable);
    }

    /**
     * BRETIREDON is the operator (or the retirement seeder) saying this model
     * is gone on purpose. Re-probing it and paging about the same 404 every
     * hour is how the incident mail trained people to ignore it.
     */
    public function testARecordedRetirementIsNotNews(): void
    {
        $dropped = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');
        $dropped->setRetiredOn(new \DateTimeImmutable('2026-08-19'));

        $run = $this->evaluatorFor(
            $dropped,
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Gone],
        )->run(dryRun: true);

        self::assertSame([], $run->verdicts, 'A retired model must not produce a verdict');
        self::assertSame([], $run->alertsRaised, 'A recorded retirement must not page operators');
        self::assertSame(0, $this->lastProbe->confirmCalls, 'A retired model must not be re-asked');
    }

    /**
     * An operator-disabled row without a retirement date is a different claim
     * ("we switched this off") and must still be checked — it can come back.
     * But switching it off was the operator's answer already, so it must not
     * page anyone about the model they chose not to use.
     */
    public function testAnOperatorDisabledRowWithoutRetirementIsStillCheckedButNeverAlerts(): void
    {
        $model = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');
        $model->setActive(0);

        $run = $this->evaluatorFor(
            $model,
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Gone],
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Offline, $run->verdicts[0]->state);
        self::assertTrue($run->verdicts[0]->switchedOff);
        self::assertFalse($run->verdicts[0]->needsAttention());
        self::assertSame([], $run->alertsRaised);
    }

    /**
     * A row the automation switched off is off because it failed. That is
     * exactly what an operator has to hear about.
     */
    public function testAnAutoDisabledRowStillAlerts(): void
    {
        $model = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');
        $model->setActive(0);
        $health = (new ModelHealth())->setModelId(9)->setAutoDisabled(true);

        $run = $this->evaluatorFor(
            $model,
            ['openai/gpt-oss-120b'],
            ['llama-3.3-70b-versatile' => ModelProbeResult::Gone],
            healthByModel: [9 => $health],
        )->run(dryRun: true);

        self::assertSame(ModelHealthState::Offline, $run->verdicts[0]->state);
        self::assertFalse($run->verdicts[0]->switchedOff);
        self::assertTrue($run->verdicts[0]->needsAttention());
        self::assertCount(1, $run->alertsRaised);
    }

    /**
     * Skipping the retired sibling must not hide a live model of the same
     * provider that the provider has also dropped.
     */
    public function testALiveSiblingOfARetiredModelStillAlerts(): void
    {
        $retired = self::model(9, 'Groq', 'llama-3.3-70b-versatile', 'chat');
        $retired->setRetiredOn(new \DateTimeImmutable('2026-08-19'));
        $live = self::model(400, 'Groq', 'groq-new-dead', 'chat');

        $run = $this->evaluatorFor(
            [$retired, $live],
            ['openai/gpt-oss-120b'],
            [
                'llama-3.3-70b-versatile' => ModelProbeResult::Gone,
                'groq-new-dead' => ModelProbeResult::Gone,
            ],
        )->run(dryRun: true);

        self::assertCount(1, $run->verdicts);
        self::assertSame('groq-new-dead', $run->verdicts[0]->providerId);
        self::assertSame(ModelHealthState::Offline, $run->verdicts[0]->state);
        self::assertCount(1, $run->alertsRaised);
        self::assertSame(['groq-new-dead'], $run->alertsRaised[0]->modelNames);
        self::assertSame(1, $this->lastProbe->confirmCalls, 'Only the live sibling may be confirmed');
    }
}
