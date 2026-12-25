<?php

declare(strict_types=1);

namespace App\Tests\Service;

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
use App\Service\Usage\AiUsageSpecBuilder;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\FacadeMeteredChat;
use App\Service\Usage\RecordedUsage;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The usage row of a Gemini text-to-speech call (#4034): billed by the tokens
 * Google bills, whatever writer recorded the call and whatever it knew.
 *
 * The rates are those through 2026-12-31 ($0.50 per 1M text input tokens, $9
 * per 1M audio output tokens). The step of 2027-01-01 doubles them by the time
 * of the request; a run from that date on expects the doubled cost.
 */
final class RateLimitServiceSpeechTokensTest extends TestCase
{
    private const GEMINI_TTS = 451;
    private const GROK_TTS = 320;

    private RateLimitService $service;
    private AiUsageSpecBuilder $specBuilder;

    /** @var array<string, mixed>|null the parameters of the BUSELOG insert */
    private ?array $row = null;

    protected function setUp(): void
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturnCallback(fn (int $id): ?Model => match ($id) {
            self::GEMINI_TTS => $this->model('Google', 'gemini-3.8-flash-tts', 0.50, 9.00, 'per1M', ['audio_tokens_per_second' => 25]),
            self::GROK_TTS => $this->model('xAI', 'grok-tts', 0.000015, 0.0, 'perChar', ['pricing_mode' => 'per_character']),
            default => null,
        });
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);
        $costs = new CostCalculationService($models, $history, new NullLogger());

        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params): int {
            self::assertStringContainsString('INSERT INTO BUSELOG', $sql);
            $this->row = $params;

            return 1;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        $this->service = new RateLimitService(
            $this->createStub(ConfigRepository::class),
            $em,
            new NullLogger(),
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_1RealProId'])), $this->createStub(ConfigRepository::class)),
            $costs,
            $this->createStub(CostBudgetCalculator::class),
        );
        $this->specBuilder = new AiUsageSpecBuilder($costs, $this->service, $models);
    }

    public function testTheTokensGoogleReportedAreTheTokensOfTheRow(): void
    {
        $recorded = $this->record(self::GEMINI_TTS, [
            'characters' => 170,
            'speech_tokens' => ['text_in' => 40, 'audio_out' => 250],
            'audio_seconds' => 10.0,
        ]);

        self::assertSame([40, 250, 290], [$recorded->promptTokens, $recorded->completionTokens, $recorded->totalTokens]);
        // 40 x $0.50/1M + 250 x $9/1M, doubled from 2027-01-01.
        self::assertSame($this->inForce('0.002270', '0.004540'), $recorded->rawCost);
        self::assertSame([40, 250, 290, 0], [$this->row['prompt_tokens'], $this->row['completion_tokens'], $this->row['tokens'], $this->row['estimated']]);
        self::assertSame($recorded->rawCost, $this->row['cost']);
    }

    /**
     * Ten seconds of audio are 250 audio tokens. Per character the two texts
     * cost $0.00252 and $0.00084; Google charges the same $0.00225 for both.
     */
    public function testTenSecondsOfAudioCostTheSameForRunningTextAndForAListOfNumbers(): void
    {
        $runningText = $this->record(self::GEMINI_TTS, ['characters' => 168, 'audio_seconds' => 10.0]);
        $numbers = $this->record(self::GEMINI_TTS, ['characters' => 56, 'audio_seconds' => 10.0]);

        self::assertSame(250, $runningText->completionTokens);
        self::assertSame(250, $numbers->completionTokens);
        // The audio costs $0.00225 both times. The text Google reads is billed
        // on top at $0.50 per 1M tokens: 42 and 14 tokens, $0.000021 and $0.000007.
        self::assertSame($this->inForce('0.002271', '0.004542'), $runningText->rawCost);
        self::assertSame($this->inForce('0.002257', '0.004514'), $numbers->rawCost);
    }

    public function testAnAnswerWithoutUsageIsNeverBilledAtZero(): void
    {
        $recorded = $this->record(self::GEMINI_TTS, ['characters' => 56, 'audio_seconds' => 21.29]);

        // 21.29 seconds at 25 tokens a second: 533 audio tokens.
        self::assertSame(533, $recorded->completionTokens);
        self::assertGreaterThan(0.0, (float) $recorded->rawCost);
        self::assertSame(0, $this->row['estimated'], 'The length of the audio is what Google bills, not an estimate.');
    }

    /** A cancelled or detached job has no answer: the estimate is in tokens, as the charge is. */
    public function testACallWithoutAnAnswerIsEstimatedInTheUnitItIsChargedIn(): void
    {
        $recorded = $this->record(self::GEMINI_TTS, ['characters' => 150]);

        self::assertSame([38, 250, 288], [$recorded->promptTokens, $recorded->completionTokens, $recorded->totalTokens]);
        self::assertSame($this->inForce('0.002269', '0.004538'), $recorded->rawCost);
        self::assertSame(1, $this->row['estimated']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function calls(): iterable
    {
        yield 'tokens Google reported' => [['characters' => 170, 'speech_tokens' => ['text_in' => 40, 'audio_out' => 250], 'audio_seconds' => 10.0]];
        yield 'an answer without usage' => [['characters' => 56, 'audio_seconds' => 21.29]];
        yield 'no answer' => [['characters' => 150]];
    }

    /**
     * The pipeline hook previews a call before a writer records it, and
     * shadow mode compares the two: they must agree to the token.
     *
     * @param array<string, mixed> $mediaUsage
     */
    #[DataProvider('calls')]
    public function testThePreviewOfACallIsItsRecordedCharge(array $mediaUsage): void
    {
        $metadata = ['provider' => 'google', 'model' => 'gemini-3.8-flash-tts', 'model_id' => self::GEMINI_TTS, 'media_usage' => $mediaUsage];

        $preview = $this->specBuilder->preview($metadata);
        $recorded = $this->service->recordUsage($this->user(), 'AUDIOS', $metadata);

        self::assertSame(
            [$recorded->rawCost, $recorded->chargedCost, $recorded->promptTokens, $recorded->completionTokens, $recorded->totalTokens],
            [$preview->rawCost, $preview->chargedCost, $preview->promptTokens, $preview->completionTokens, $preview->totalTokens],
        );
        self::assertGreaterThan(0.0, (float) $preview->rawCost);
    }

    /**
     * A "read this aloud" turn writes more rows that name the speech model
     * than the one of the speech: the chat row of the turn, and, until #4139,
     * a row of the chat stream when a job in the background made the audio.
     * Neither holds speech. Estimated from their text they charged the request three
     * times: twice here at the text rate, once on the row of the speech.
     *
     * @param array<string, mixed> $metadata
     */
    #[DataProvider('rowsWithoutSpeech')]
    public function testARowOfTheSpeechModelWithoutSpeechCostsNothing(string $action, array $metadata): void
    {
        $metadata += ['provider' => 'google', 'model' => 'gemini-3.8-flash-tts', 'model_id' => self::GEMINI_TTS];

        $recorded = $this->service->recordUsage($this->user(), $action, $metadata);

        self::assertSame('0.000000', $recorded->rawCost);
        self::assertSame([0, 0, 0], [$recorded->promptTokens, $recorded->completionTokens, $recorded->totalTokens]);
        self::assertNotNull($this->row);
        self::assertSame($action, $this->row['action']);
        self::assertSame([0, 0, '0.000000'], [$this->row['tokens'], $this->row['estimated'], $this->row['cost']]);
        self::assertSame($recorded->rawCost, $this->specBuilder->preview($metadata)->rawCost, 'The preview is the charge.');
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function rowsWithoutSpeech(): iterable
    {
        $request = str_repeat('Read this aloud. ', 180);

        yield 'the chat row of the turn' => ['MESSAGES', FacadeMeteredChat::messages(
            ['provider' => 'google', 'model' => 'gemini-3.8-flash-tts', 'model_id' => self::GEMINI_TTS],
            'WEB',
            $request,
            '__AUDIO_GENERATED__',
            ['chat_id' => 12],
        )];
        yield 'the row the stream wrote for a job in the background until #4139' => ['AUDIOS', [
            'chat_id' => 12,
            'source' => 'WEB',
            'response_bytes' => 0,
            'input_text' => $request,
            'media_usage' => [],
        ]];
        yield 'a row that knows the size of the audio file only' => ['AUDIOS', ['response_bytes' => 96_000]];
        yield 'a token count of the old API' => ['AUDIOS', ['tokens' => 750]];
    }

    /** The same rows on a per-character row are estimated from their text, as they always were. */
    public function testARowWithoutSpeechOnAPerCharacterRowIsUnchanged(): void
    {
        $recorded = $this->service->recordUsage($this->user(), 'MESSAGES', FacadeMeteredChat::messages(
            ['provider' => 'xai', 'model' => 'grok-tts', 'model_id' => self::GROK_TTS],
            'WEB',
            str_repeat('Read this aloud. ', 180),
            '__AUDIO_GENERATED__',
        ));

        self::assertSame(770, $recorded->totalTokens);
        self::assertSame(1, $this->row['estimated'] ?? null);
    }

    /** Out of scope of #4034: a provider that bills the characters itself. */
    public function testARowBilledPerCharacterIsStillBilledByTheCharacter(): void
    {
        $recorded = $this->record(self::GROK_TTS, ['characters' => 1000, 'audio_seconds' => 60.0]);

        self::assertSame('0.015000', $recorded->rawCost);
        self::assertSame([0, 0, 0], [$recorded->promptTokens, $recorded->completionTokens, $recorded->totalTokens]);
    }

    /**
     * @param array<string, mixed> $mediaUsage
     */
    private function record(int $modelId, array $mediaUsage): RecordedUsage
    {
        return $this->service->recordUsage($this->user(), 'AUDIOS', [
            'provider' => 'google',
            'model' => 'gemini-3.8-flash-tts',
            'model_id' => $modelId,
            'media_usage' => $mediaUsage,
        ]);
    }

    /** The cost at the rates in force now: Google doubles both on 2027-01-01. */
    private function inForce(string $through2026, string $from2027): string
    {
        return time() < (new \DateTimeImmutable('2027-01-01 00:00:00', new \DateTimeZone('UTC')))->getTimestamp() ? $through2026 : $from2027;
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(1);

        return $user;
    }

    /**
     * @param array<string, mixed> $json
     */
    private function model(string $service, string $providerId, float $priceIn, float $priceOut, string $unit, array $json): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getService')->willReturn($service);
        $model->method('getProviderId')->willReturn($providerId);
        $model->method('getPriceIn')->willReturn($priceIn);
        $model->method('getPriceOut')->willReturn($priceOut);
        $model->method('getInUnit')->willReturn($unit);
        $model->method('getOutUnit')->willReturn($unit);
        $model->method('getJson')->willReturn($json);

        return $model;
    }
}
