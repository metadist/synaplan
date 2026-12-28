<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\AI\Service\HuggingFaceRouterPins;
use App\AI\Service\ModelPriceReferences;
use App\Command\SyncModelPricesCommand;
use App\Entity\Model;
use App\Entity\ModelPriceHistory;
use App\Model\CatalogPriceOwnership;
use App\Model\ModelCatalog;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class SyncModelPricesCommandTest extends TestCase
{
    private HttpClientInterface&MockObject $httpClient;
    private ModelRepository&MockObject $modelRepository;
    private ModelPriceHistoryRepository&MockObject $priceHistoryRepository;
    private EntityManagerInterface&MockObject $em;
    private CommandTester $commandTester;

    protected function setUp(): void
    {
        $this->httpClient = $this->createMock(HttpClientInterface::class);
        $this->modelRepository = $this->createMock(ModelRepository::class);
        $this->priceHistoryRepository = $this->createMock(ModelPriceHistoryRepository::class);
        $this->em = $this->createMock(EntityManagerInterface::class);

        // An empty registry by default, so no test here depends on which LiteLLM
        // errors the live ModelCatalog::LITELLM_DEVIATIONS happens to record.
        $this->commandTester = $this->buildCommandTester([]);
    }

    /**
     * @param array<string, array{
     *     litellm_in?: float,
     *     litellm_out?: float,
     *     litellm_cache_read?: float,
     *     litellm_cache_write?: float,
     *     litellm_cache_write_1h?: float,
     *     litellm_in_above?: float,
     *     litellm_out_above?: float,
     *     litellm_cache_read_above?: float,
     *     source: string,
     *     verifiedOn: string,
     *     reason: string
     * }> $deviations
     */
    private function buildCommandTester(array $deviations): CommandTester
    {
        $command = new SyncModelPricesCommand(
            new ModelPriceReferences($this->httpClient),
            $this->modelRepository,
            $this->priceHistoryRepository,
            $this->em,
            new NullLogger(),
            $deviations,
        );

        $application = new Application();
        $application->addCommand($command);

        return new CommandTester($application->find('app:sync-model-prices'));
    }

    public function testSuccessWithNoModels(): void
    {
        $this->mockLiteLLMResponse([]);
        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([]);

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('Price sync complete', $this->commandTester->getDisplay());
    }

    public function testFailsWhenLiteLLMFetchFails(): void
    {
        // @phpstan-ignore-next-line
        $this->httpClient->method('request')->willThrowException(new \RuntimeException('Network error'));

        $this->commandTester->execute([]);

        $this->assertSame(Command::FAILURE, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('Failed to fetch LiteLLM prices', $this->commandTester->getDisplay());
    }

    public function testDryRunDoesNotFlush(): void
    {
        $model = $this->createModelMock('openai', 'gpt-4o', 3.0, 15.0);

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000020,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('flush');
        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('[DRY-RUN]', $this->commandTester->getDisplay());
    }

    public function testSkipsLocalProviders(): void
    {
        $ollamaModel = $this->createModelMock('ollama', 'llama3', 0.0, 0.0);

        $this->mockLiteLLMResponse([]);
        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$ollamaModel]);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
    }

    public function testNullPriceProtection(): void
    {
        $model = $this->createModelMock('openai', 'gpt-4o', 3.0, 15.0);

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'input_cost_per_token' => 0.0,
                'output_cost_per_token' => 0.0,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('null-price protected', $output);
        $this->assertStringContainsString('Null-price protected (1)', $output);
        $this->assertStringContainsString('openai/gpt-4o (ID 1)', $output);
    }

    public function testSkipsAdminPricesWithoutForce(): void
    {
        $model = $this->createModelMock('openai', 'gpt-4o', 3.0, 15.0);

        $adminPrice = $this->createMock(ModelPriceHistory::class);
        $adminPrice->method('getSource')->willReturn('admin');

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000020,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn($adminPrice);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        // Assert the stable label, not "1 skipped" — SymfonyStyle wraps the summary
        // box between the count and the label. No persist above already proves the
        // admin-skip branch was taken.
        $this->assertStringContainsString('skipped (admin)', $this->commandTester->getDisplay());
    }

    public function testUpdatesModelWithChangedPrices(): void
    {
        $model = $this->createModelMock('openai', 'gpt-4o', 3.0, 15.0);

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000020,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('1 updated', $this->commandTester->getDisplay());
    }

    public function testProviderFilterSkipsOtherProviders(): void
    {
        $openaiModel = $this->createModelMock('openai', 'gpt-4o', 3.0, 15.0);
        $anthropicModel = $this->createModelMock('anthropic', 'claude-3-sonnet', 3.0, 15.0);

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000020,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$openaiModel, $anthropicModel]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--provider' => 'openai']);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
    }

    public function testMatchesPrefixedModelKey(): void
    {
        $model = $this->createModelMock('groq', 'qwen/qwen3.6-27b', 0.5, 0.8);

        $this->mockLiteLLMResponse([
            'groq/qwen/qwen3.6-27b' => [
                'input_cost_per_token' => 0.0000006,
                'output_cost_per_token' => 0.0000008,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->once())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('1 updated', $this->commandTester->getDisplay());
    }

    public function testMatchesGeminiPrefixedModelKey(): void
    {
        $model = $this->createModelMock('google', 'gemini-1.5-pro', 1.0, 2.0);

        $this->mockLiteLLMResponse([
            'gemini/gemini-1.5-pro' => [
                'input_cost_per_token' => 0.0000015,
                'output_cost_per_token' => 0.000003,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->once())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
    }

    public function testSkipsWhenPriceUnchanged(): void
    {
        // Price in DB is already 5.0 per1M (= 0.000005 per token)
        $model = $this->createModelMock('openai', 'gpt-4o', 5.0, 20.0);

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000020,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('0 updated', $output);
        $this->assertStringContainsString('1 unchanged', $output);
    }

    public function testMatchesCaseInsensitiveServicePrefix(): void
    {
        $model = $this->createModelMock('Groq', 'qwen/qwen3.6-27b', 0.5, 0.8);

        $this->mockLiteLLMResponse([
            'groq/qwen/qwen3.6-27b' => [
                'input_cost_per_token' => 0.0000006,
                'output_cost_per_token' => 0.0000008,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->once())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('1 updated', $this->commandTester->getDisplay());
    }

    public function testMatchesGeminiPrefixWithCapitalizedService(): void
    {
        $model = $this->createModelMock('Google', 'gemini-2.5-pro', 1.0, 2.0);

        $this->mockLiteLLMResponse([
            'gemini/gemini-2.5-pro' => [
                'input_cost_per_token' => 0.0000015,
                'output_cost_per_token' => 0.000003,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->once())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
    }

    public function testMatchesNonChatModeModels(): void
    {
        $model = $this->createModelMock('openai', 'text-embedding-3-large', 0.01, 0.0);

        $this->mockLiteLLMResponse([
            'text-embedding-3-large' => [
                'input_cost_per_token' => 0.00000013,
                'output_cost_per_token' => 0.0,
                'mode' => 'embedding',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->once())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('1 updated', $this->commandTester->getDisplay());
    }

    public function testProviderFilterCaseInsensitive(): void
    {
        $model = $this->createModelMock('OpenAI', 'gpt-4o', 3.0, 15.0);

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000020,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->once())->method('persist');

        $this->commandTester->execute(['--provider' => 'openai']);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('1 updated', $this->commandTester->getDisplay());
    }

    public function testModeMismatchTtsIsReportedNotWritten(): void
    {
        // tts-1 is per_token in the catalog (no explicit mode) but LiteLLM says
        // audio_speech/per_character. The two numbers measure different things, so
        // this is a structural mode mismatch: reported for a human, never written.
        $model = $this->createModelMock('openai', 'tts-1', 0.0, 0.0);

        $this->mockLiteLLMResponse([
            'tts-1' => [
                'mode' => 'audio_speech',
                'input_cost_per_character' => 0.000015,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Pricing-mode mismatch', $output);
        $this->assertStringContainsString('litellm=per_character', $output);
    }

    public function testSameModeTranscriptionIsCheckedAndClean(): void
    {
        // whisper is authored per_second in the catalog (perhour unit, #1314) and
        // LiteLLM agrees on per_second. Same mode → the sync DOES check it. Here the
        // normalised prices match, so it is counted as unchanged (not skipped).
        // $0.111/hour ÷ 3600 = $0.0000308333/sec.
        $model = $this->createNonTokenModelMock(
            'openai',
            'whisper-1',
            priceIn: 0.111,
            inUnit: 'perhour',
            priceOut: 0.0,
            outUnit: '-',
            mode: 'per_second',
        );

        $this->mockLiteLLMResponse([
            'whisper-1' => [
                'mode' => 'audio_transcription',
                'input_cost_per_second' => 0.111 / 3600,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('1 unchanged', $output);
        $this->assertStringNotContainsString('Non-per-token price drift', $output);
    }

    public function testSameModeTranscriptionDriftIsDetectedNotWritten(): void
    {
        // Same as above but LiteLLM's per-second price has moved. The sync must
        // DETECT the drift (this is the whole point of #1318 — whisper/tts/veo/imagen
        // are no longer invisible), report it for a human, but never auto-write a
        // hand-authored media row.
        $model = $this->createNonTokenModelMock(
            'openai',
            'whisper-1',
            priceIn: 0.111,
            inUnit: 'perhour',
            priceOut: 0.0,
            outUnit: '-',
            mode: 'per_second',
        );

        $this->mockLiteLLMResponse([
            'whisper-1' => [
                'mode' => 'audio_transcription',
                'input_cost_per_second' => 0.0002, // way off the $0.0000308/sec catalog value
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Non-per-token price drift', $output);
        $this->assertStringContainsString('Price drift detected', $output);
    }

    public function testCatalogPerImageDriftDetectedButNotWritten(): void
    {
        // A per_image catalog model vs a per_image LiteLLM value: same mode, so the
        // sync compares and detects drift (0.042 vs 0.099), but still never writes
        // the hand-maintained tier row.
        $model = $this->createNonTokenModelMock(
            'openai',
            'gpt-image-1',
            priceIn: 0.0,
            inUnit: 'perImage',
            priceOut: 0.042,
            outUnit: 'perImage',
            mode: 'per_image',
            id: 29,
        );

        $this->mockLiteLLMResponse([
            'gpt-image-1' => [
                'mode' => 'image_generation',
                'output_cost_per_image' => 0.099,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Non-per-token price drift', $output);
        $this->assertStringContainsString('gpt-image-1', $output);
    }

    public function testResolutionTierDriftIsDetectedWhenHeadlineMatches(): void
    {
        // Veo-shaped row: the headline per-second rate still agrees with LiteLLM's
        // base rate, but the 1080p tier that billing actually charges from has
        // moved. Comparing the headline alone reports "unchanged" and hides a live
        // mispricing, which is exactly how the Veo 3.1 Fast overcharge stayed
        // invisible.
        $model = $this->createNonTokenModelMock(
            'google',
            'veo-3.1-fast-generate-preview',
            priceIn: 0.0,
            inUnit: '-',
            priceOut: 0.10,
            outUnit: 'persec',
            mode: 'per_second',
            id: 195,
            resolutionPrices: ['720p' => 0.10, '1080p' => 0.18, '4K' => 0.30],
        );

        $this->mockLiteLLMResponse([
            'gemini/veo-3.1-fast-generate-preview' => [
                'mode' => 'video_generation',
                'output_cost_per_second' => 0.10,
                'output_cost_per_second_1080p' => 0.12,
                'output_cost_per_second_4k' => 0.30,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Non-per-token price drift', $output);
        $this->assertStringContainsString('resolution tiers', $output);
        $this->assertStringContainsString('1080p:', $output);
        // The tiers that agree must not be listed, or every report becomes noise.
        $this->assertStringNotContainsString('720p:', $output);
        $this->assertStringNotContainsString('4K:', $output);
    }

    public function testResolutionTierWithoutUpstreamKeyBillsAtTheBaseRate(): void
    {
        // Veo 3.1 Standard: Google charges one rate for both 720p and 1080p, so
        // LiteLLM publishes no _1080p key at all — it only lists tiers that cost
        // more than the base. An absent tier key therefore means "bills at the base
        // rate" and must not be read as drift.
        $model = $this->createNonTokenModelMock(
            'google',
            'veo-3.1-generate-preview',
            priceIn: 0.0,
            inUnit: '-',
            priceOut: 0.40,
            outUnit: 'persec',
            mode: 'per_second',
            id: 45,
            resolutionPrices: ['720p' => 0.40, '1080p' => 0.40, '4K' => 0.60],
        );

        $this->mockLiteLLMResponse([
            'gemini/veo-3.1-generate-preview' => [
                'mode' => 'video_generation',
                'output_cost_per_second' => 0.40,
                'output_cost_per_second_4k' => 0.60,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('1 unchanged', $output);
        $this->assertStringNotContainsString('Non-per-token price drift', $output);
    }

    public function testTieredHeadlineIsNotComparedAgainstLiteLLMBaseRate(): void
    {
        // xAI Grok Imagine Video (#1772): the catalog sets the headline to the
        // default render (720p = 0.07), LiteLLM's base rate is its cheapest tier
        // (480p = 0.05), and the two tier tables agree exactly. Comparing headline
        // against base flagged a correctly priced row every day. On a tiered row
        // only the tiers — the table billing charges from — are compared.
        $model = $this->createNonTokenModelMock(
            'xAI',
            'grok-imagine-video',
            priceIn: 0.0,
            inUnit: '-',
            priceOut: 0.07,
            outUnit: 'persec',
            mode: 'per_second',
            id: 317,
            resolutionPrices: ['480p' => 0.05, '720p' => 0.07],
        );

        $this->mockLiteLLMResponse([
            'xai/grok-imagine-video' => [
                'mode' => 'video_generation',
                'output_cost_per_second' => 0.05,
                'output_cost_per_second_480p' => 0.05,
                'output_cost_per_second_720p' => 0.07,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('1 unchanged', $output);
        $this->assertStringNotContainsString('Non-per-token price drift', $output);
    }

    public function testTieredRowStillDriftsWhenATierMoves(): void
    {
        // Skipping the headline must not blind the check: a repriced 720p tier on
        // the same xAI row is still drift.
        $model = $this->createNonTokenModelMock(
            'xAI',
            'grok-imagine-video',
            priceIn: 0.0,
            inUnit: '-',
            priceOut: 0.07,
            outUnit: 'persec',
            mode: 'per_second',
            id: 317,
            resolutionPrices: ['480p' => 0.05, '720p' => 0.07],
        );

        $this->mockLiteLLMResponse([
            'xai/grok-imagine-video' => [
                'mode' => 'video_generation',
                'output_cost_per_second' => 0.05,
                'output_cost_per_second_720p' => 0.09,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('720p: 0.07000000 vs 0.09000000', $this->commandTester->getDisplay());
    }

    public function testRerankOutputRateFromLiteLLMIsIgnored(): void
    {
        // Jina (#1772): LiteLLM mirrors the input rate into output_cost_per_token
        // on its rerank entry. A reranker returns scores, never billable output,
        // so only the input side is compared; here it agrees → unchanged.
        $model = $this->createModelMock('jina', 'jina-reranker-v2-base-multilingual', 0.05, 0.0, id: 345);

        $this->mockLiteLLMResponse([
            'jina-reranker-v2-base-multilingual' => [
                'mode' => 'rerank',
                'input_cost_per_token' => 0.00000005,
                'output_cost_per_token' => 0.00000005,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('1 unchanged', $this->commandTester->getDisplay());
    }

    public function testRerankPerQueryPricingIsAStructuralMismatch(): void
    {
        // A catalog row still on implicit per_token (no json.pricing_mode)
        // cannot be compared to LiteLLM's per_request query rate — that stays
        // a structural mismatch. BID 346 now authors per_request; see the
        // same-mode test below.
        $model = $this->createModelMock('cohere', 'rerank-v3.5', 2.0, 0.0, id: 346);

        $this->mockLiteLLMResponse([
            'rerank-v3.5' => [
                'mode' => 'rerank',
                'input_cost_per_query' => 0.002,
                'input_cost_per_token' => 0.0,
                'output_cost_per_token' => 0.0,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('litellm=per_request', $output);
        $this->assertStringNotContainsString('Null-price protected', $output);
    }

    public function testRerankPerQueryPricingMatchesCatalogPerRequest(): void
    {
        $model = $this->createMock(Model::class);
        $model->method('getId')->willReturn(346);
        $model->method('getService')->willReturn('cohere');
        $model->method('getProviderId')->willReturn('rerank-v3.5');
        $model->method('getPriceIn')->willReturn(2.0);
        $model->method('getPriceOut')->willReturn(0.0);
        $model->method('getInUnit')->willReturn('per1K');
        $model->method('getOutUnit')->willReturn('-');
        $model->method('getJson')->willReturn(['pricing_mode' => 'per_request']);

        $this->mockLiteLLMResponse([
            'rerank-v3.5' => [
                'mode' => 'rerank',
                'input_cost_per_query' => 0.002,
                'input_cost_per_token' => 0.0,
                'output_cost_per_token' => 0.0,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('1 unchanged', $output);
        $this->assertStringNotContainsString('Pricing-mode mismatch', $output);
    }

    public function testKnownDeviationIsReportedButIsNotDrift(): void
    {
        // The catalog keeps Jina's official $0.05 while LiteLLM says 0.018. With
        // the LiteLLM value pinned in the registry the row is a known deviation:
        // listed for transparency, excluded from the drift exit code.
        $model = $this->createModelMock('jina', 'jina-reranker-v2-base-multilingual', 0.05, 0.0, id: 345);
        $tester = $this->buildCommandTester($this->jinaDeviation());

        $this->mockLiteLLMResponse([
            'jina-reranker-v2-base-multilingual' => [
                'mode' => 'rerank',
                'input_cost_per_token' => 0.000000018,
                'output_cost_per_token' => 0.000000018,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $tester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $output = $tester->getDisplay();
        $this->assertStringContainsString('Known LiteLLM deviations', $output);
        $this->assertStringContainsString('https://api.jina.ai/v1/models', $output);
        $this->assertStringNotContainsString('[DRY-RUN]', $output);
        $this->assertStringNotContainsString('Price drift detected', $output);
    }

    public function testDeviationBecomesObsoleteWhenLiteLLMAgrees(): void
    {
        // Upstream fixed its value: LiteLLM now says exactly what the catalog says.
        // The entry is dead weight — reported for deletion, not as drift.
        $model = $this->createModelMock('jina', 'jina-reranker-v2-base-multilingual', 0.05, 0.0, id: 345);
        $tester = $this->buildCommandTester($this->jinaDeviation());

        $this->mockLiteLLMResponse([
            'jina-reranker-v2-base-multilingual' => [
                'mode' => 'rerank',
                'input_cost_per_token' => 0.00000005,
                'output_cost_per_token' => 0.0,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $tester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $output = $tester->getDisplay();
        $this->assertStringContainsString('Obsolete LiteLLM deviations', $output);
        $this->assertStringContainsString('delete the LITELLM_DEVIATIONS entry', $output);
        $this->assertStringNotContainsString('Known LiteLLM deviations', $output);
    }

    public function testDeviationDoesNotSilenceAThirdValue(): void
    {
        // LiteLLM moved off the pinned 0.018 to a value nobody has verified. The
        // entry covers exactly the pair a human looked at — anything else is drift.
        $model = $this->createModelMock('jina', 'jina-reranker-v2-base-multilingual', 0.05, 0.0, id: 345);
        $tester = $this->buildCommandTester($this->jinaDeviation());

        $this->mockLiteLLMResponse([
            'jina-reranker-v2-base-multilingual' => [
                'mode' => 'rerank',
                'input_cost_per_token' => 0.00000003,
                'output_cost_per_token' => 0.0,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $tester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $tester->getStatusCode());
        $this->assertStringContainsString('[DRY-RUN] jina-reranker-v2-base-multilingual', $tester->getDisplay());
    }

    public function testDeviationIsScopedToTheService(): void
    {
        // Same providerId at another service must not inherit the entry.
        $model = $this->createModelMock('voyage', 'jina-reranker-v2-base-multilingual', 0.05, 0.0, id: 999);
        $tester = $this->buildCommandTester($this->jinaDeviation());

        $this->mockLiteLLMResponse([
            'voyage/jina-reranker-v2-base-multilingual' => [
                'mode' => 'rerank',
                'input_cost_per_token' => 0.000000018,
                'output_cost_per_token' => 0.0,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $tester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $tester->getStatusCode());
    }

    public function testLiteLLMSourceUrlIsPrintedNextToFlaggedModels(): void
    {
        // LiteLLM records where it read a price; the report hands that URL to the
        // person verifying so this repo never keeps its own list of price pages.
        $model = $this->createModelMock('openai', 'gpt-4o', 3.0, 15.0);

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000020,
                'mode' => 'chat',
                'source' => 'https://openai.com/api/pricing/',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true]);

        $this->assertStringContainsString('| source: https://openai.com/api/pricing/', $this->commandTester->getDisplay());
    }

    /**
     * @return array<string, array{litellm_in: float, litellm_out: float, source: string, verifiedOn: string, reason: string}>
     */
    private function jinaDeviation(): array
    {
        return [
            'jina:jina-reranker-v2-base-multilingual' => [
                'litellm_in' => 0.018,
                'litellm_out' => 0.0,
                'source' => 'https://api.jina.ai/v1/models',
                'verifiedOn' => '2026-09-10',
                'reason' => 'LiteLLM lists the pre-increase rate.',
            ],
        ];
    }

    public function testMissingCacheReadOverrideDetectedViaEffectiveRate(): void
    {
        // Opus-5.5-like: Anthropic row with no authored cache_read_price_per_1M
        // falls back to 0.1x input ($0.50 on $5). LiteLLM says 0.05x ($0.25) → drift.
        $model = $this->createModelMock('Anthropic', 'claude-opus-test', 5.0, 25.0, id: 373);

        $this->mockLiteLLMResponse([
            'anthropic/claude-opus-test' => [
                'mode' => 'chat',
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000025,
                'cache_read_input_token_cost' => 0.00000025,
                'source' => 'https://example.com/anthropic',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Cache / long-context price drift', $output);
        $this->assertStringContainsString('cache read: catalog 0.500000 (effective, fallback 0.1x) vs litellm 0.250000', $output);
        $this->assertStringContainsString('cache/tier drift', $output);
        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $output) ?? '';
        $this->assertMatchesRegularExpression('/cache\/tier drift.*unmatched/s', $plain);
    }

    public function testAuthoredCacheReadMatchingLiteLLMIsNotDrift(): void
    {
        $model = $this->createModelMock('Anthropic', 'claude-opus-test', 5.0, 25.0, id: 373, json: [
            'cache_read_price_per_1M' => 0.25,
        ]);

        $this->mockLiteLLMResponse([
            'anthropic/claude-opus-test' => [
                'mode' => 'chat',
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000025,
                'cache_read_input_token_cost' => 0.00000025,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringNotContainsString('Cache / long-context price drift', $this->commandTester->getDisplay());
    }

    public function testCacheWriteMismatchIsDetected(): void
    {
        $model = $this->createModelMock('OpenAI', 'gpt-cache-write', 10.0, 30.0, id: 400, json: [
            'cache_write_multiplier' => 1.25,
        ]);

        $this->mockLiteLLMResponse([
            'gpt-cache-write' => [
                'mode' => 'chat',
                'input_cost_per_token' => 0.00001,
                'output_cost_per_token' => 0.00003,
                'cache_creation_input_token_cost' => 0.000015,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('cache write: catalog 12.500000 (effective, 1.25x) vs litellm 15.000000', $this->commandTester->getDisplay());
    }

    public function testAnthropicCacheWrite1hMismatchIsDetected(): void
    {
        $model = $this->createModelMock('Anthropic', 'claude-write-1h', 5.0, 25.0, id: 401);

        $this->mockLiteLLMResponse([
            'anthropic/claude-write-1h' => [
                'mode' => 'chat',
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000025,
                'cache_creation_input_token_cost' => 0.00000625,
                'cache_creation_input_token_cost_above_1hr' => 0.000008,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('cache write 1h: catalog 10.000000 (effective, 2x) vs litellm 8.000000', $this->commandTester->getDisplay());
    }

    public function testLongContextTierPriceMismatchIsDetected(): void
    {
        // gpt-6.2-sol has CONTEXT_PRICING: above 272k in=4.0. LiteLLM says 3.0 → drift.
        $model = $this->createModelMock('OpenAI', 'gpt-6.2-sol', 2.0, 10.0, id: 250, json: [
            'cache_read_price_per_1M' => 0.10,
        ]);

        $this->mockLiteLLMResponse([
            'gpt-6.2-sol' => [
                'mode' => 'chat',
                'input_cost_per_token' => 0.000002,
                'output_cost_per_token' => 0.00001,
                'cache_read_input_token_cost' => 0.0000001,
                'input_cost_per_token_above_272k_tokens' => 0.000003,
                'output_cost_per_token_above_272k_tokens' => 0.000015,
                'cache_read_input_token_cost_above_272k_tokens' => 0.0000002,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('long-context in (above_272k_tokens): catalog 4.000000 vs litellm 3.000000', $this->commandTester->getDisplay());
    }

    public function testMissingLongContextTierIsDrift(): void
    {
        $model = $this->createModelMock('OpenAI', 'gpt-no-tier', 2.0, 8.0, id: 402);

        $this->mockLiteLLMResponse([
            'gpt-no-tier' => [
                'mode' => 'chat',
                'input_cost_per_token' => 0.000002,
                'output_cost_per_token' => 0.000008,
                'input_cost_per_token_above_272k_tokens' => 0.000004,
                'output_cost_per_token_above_272k_tokens' => 0.000016,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('missing long-context tier (LiteLLM has above_Nk, catalog none)', $this->commandTester->getDisplay());
    }

    public function testFullyRetiredModelDoesNotFlagAMissingLongContextTier(): void
    {
        $model = $this->createModelMock('Google', 'gemini-2.5-pro', 1.25, 10.0, id: 61);

        $this->mockLiteLLMResponse([
            'gemini-2.5-pro' => [
                'litellm_provider' => 'vertex_ai-language-models',
                'mode' => 'chat',
                'input_cost_per_token' => 0.00000125,
                'output_cost_per_token' => 0.00001,
                'input_cost_per_token_above_200k_tokens' => 0.0000025,
                'output_cost_per_token_above_200k_tokens' => 0.000015,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringNotContainsString('missing long-context tier', $this->commandTester->getDisplay());
        $this->assertTrue(ModelCatalog::isFullyRetired('gemini-2.5-pro'));
    }

    /**
     * #3332: GPT-5.6 Sol (BIDs 251/252) retired on 2026-11-27 and left the
     * catalog, so isFullyRetired() no longer sees it. Its calls go to GPT-6.2
     * Sol; the old row's price is never billed and is not compared.
     */
    public function testARetiredRowIsNotCompared(): void
    {
        $model = $this->createModelMock('OpenAI', 'gpt-5.6-sol', 4.0, 20.0, id: 251, json: ['cache_read_price_per_1M' => 0.40], retired: true);

        $this->mockLiteLLMResponse([
            'gpt-5.6-sol' => [
                'mode' => 'chat',
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.00003,
                'cache_read_input_token_cost' => 0.0000005,
                'input_cost_per_token_above_272k_tokens' => 0.00001,
                'output_cost_per_token_above_272k_tokens' => 0.000045,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringNotContainsString('gpt-5.6-sol', $this->commandTester->getDisplay());
    }

    public function testCatalogTierWithoutLiteLLMTierIsNotDrift(): void
    {
        $model = $this->createModelMock('OpenAI', 'gpt-6.2-sol', 2.0, 10.0, id: 250, json: [
            'cache_read_price_per_1M' => 0.10,
        ]);

        $this->mockLiteLLMResponse([
            'gpt-6.2-sol' => [
                'mode' => 'chat',
                'input_cost_per_token' => 0.000002,
                'output_cost_per_token' => 0.00001,
                'cache_read_input_token_cost' => 0.0000001,
                // No above_272k fields — catalog tier LiteLLM lacks is informational only.
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringNotContainsString('Cache / long-context price drift', $this->commandTester->getDisplay());
    }

    public function testFlexPriorityBatchesContextTiersAreIgnored(): void
    {
        $model = $this->createModelMock('OpenAI', 'gpt-flex-only', 2.0, 8.0, id: 403);

        $this->mockLiteLLMResponse([
            'gpt-flex-only' => [
                'mode' => 'chat',
                'input_cost_per_token' => 0.000002,
                'output_cost_per_token' => 0.000008,
                'input_cost_per_token_above_272k_tokens_flex' => 0.000004,
                'input_cost_per_token_above_272k_tokens_priority' => 0.000005,
                'input_cost_per_token_above_272k_tokens_batches' => 0.000001,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringNotContainsString('missing long-context tier', $this->commandTester->getDisplay());
    }

    public function testPinnedCacheReadDeviationSilencesExactlyThatDimension(): void
    {
        $model = $this->createModelMock('xAI', 'grok-4.5', 2.0, 6.0, id: 310, json: [
            'cache_read_price_per_1M' => 0.30,
        ]);
        $tester = $this->buildCommandTester([
            'xai:grok-4.5' => [
                'litellm_cache_read' => 0.50,
                'source' => 'https://docs.x.ai/developers/models/grok-4-5',
                'verifiedOn' => '2026-09-04',
                'reason' => 'LiteLLM lists $0.50 cache-read; official is $0.30.',
            ],
        ]);

        $this->mockLiteLLMResponse([
            'xai/grok-4.5' => [
                'mode' => 'chat',
                'litellm_provider' => 'xai',
                'input_cost_per_token' => 0.000002,
                'output_cost_per_token' => 0.000006,
                'cache_read_input_token_cost' => 0.0000005,
                'input_cost_per_token_above_200k_tokens' => 0.000004,
                'output_cost_per_token_above_200k_tokens' => 0.000012,
                'cache_read_input_token_cost_above_200k_tokens' => 0.0000006,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $tester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $output = $tester->getDisplay();
        $this->assertStringContainsString('Known LiteLLM deviations', $output);
        $this->assertStringContainsString('cache read: catalog keeps 0.300000', $output);
        $this->assertStringNotContainsString('Cache / long-context price drift', $output);
    }

    /**
     * LiteLLM moved input and output but still lists the pinned cache read.
     * The sync writes the new pair and keeps the verified cache rate in the
     * row and in price history (#3332).
     */
    public function testAWriteKeepsTheVerifiedCacheRateWhileTheCacheReadIsPinned(): void
    {
        $model = $this->createMock(Model::class);
        $model->method('getId')->willReturn(76);
        $model->method('getService')->willReturn('Groq');
        $model->method('getTag')->willReturn('chat');
        $model->method('getProviderId')->willReturn('openai/gpt-oss-120b');
        $model->method('getPriceIn')->willReturn(0.33);
        $model->method('getPriceOut')->willReturn(0.71);
        $model->method('getInUnit')->willReturn('per1M');
        $model->method('getOutUnit')->willReturn('per1M');
        $model->method('getJson')->willReturn(['cache_read_price_per_1M' => 0.17]);
        $written = [];
        $model->method('setJson')->willReturnCallback(static function (array $json) use (&$written, $model): Model {
            $written[] = $json;

            return $model;
        });
        $tester = $this->buildCommandTester([
            'groq:openai/gpt-oss-120b' => [
                'litellm_cache_read' => 0.165,
                'source' => 'https://console.groq.com/docs/model/openai/gpt-oss-120b',
                'verifiedOn' => '2026-12-09',
                'reason' => 'Groq prints $0.17 cached input.',
            ],
        ]);
        $this->mockLiteLLMResponse([
            'groq/openai/gpt-oss-120b' => [
                'mode' => 'chat',
                'litellm_provider' => 'groq',
                'input_cost_per_token' => 0.0000004,
                'output_cost_per_token' => 0.0000008,
                'cache_read_input_token_cost' => 0.000000165,
            ],
        ]);
        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);
        $persisted = null;
        $this->em->expects($this->once())->method('persist')->willReturnCallback(static function (object $entry) use (&$persisted): void {
            $persisted = $entry;
        });

        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('1 updated', $tester->getDisplay());
        $this->assertInstanceOf(ModelPriceHistory::class, $persisted);
        $this->assertSame('0.40000000', $persisted->getPriceIn());
        $this->assertSame('0.17000000', $persisted->getCachePriceIn());
        $this->assertNotSame([], $written);
        foreach ($written as $json) {
            $this->assertEqualsWithDelta(0.17, $json['cache_read_price_per_1M'], 1e-9);
        }
    }

    public function testObsoletePinnedCacheDeviationIsReported(): void
    {
        $model = $this->createModelMock('xAI', 'grok-cache-pin', 2.0, 6.0, id: 404, json: [
            'cache_read_price_per_1M' => 0.30,
        ]);
        $tester = $this->buildCommandTester([
            'xai:grok-cache-pin' => [
                'litellm_cache_read' => 0.50,
                'source' => 'https://docs.x.ai/',
                'verifiedOn' => '2026-09-04',
                'reason' => 'was wrong at 0.50',
            ],
        ]);

        $this->mockLiteLLMResponse([
            'xai/grok-cache-pin' => [
                'mode' => 'chat',
                'litellm_provider' => 'xai',
                'input_cost_per_token' => 0.000002,
                'output_cost_per_token' => 0.000006,
                'cache_read_input_token_cost' => 0.0000003,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $tester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Obsolete LiteLLM deviations', $tester->getDisplay());
        $this->assertStringContainsString('remove litellm_cache_read', $tester->getDisplay());
    }

    public function testApplyPathDoesNotWriteWhenOnlyCacheDiffers(): void
    {
        $model = $this->createModelMock('Anthropic', 'claude-cache-only', 5.0, 25.0, id: 406);

        $this->mockLiteLLMResponse([
            'anthropic/claude-cache-only' => [
                'mode' => 'chat',
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000025,
                'cache_read_input_token_cost' => 0.00000025,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('Cache / long-context price drift', $this->commandTester->getDisplay());
    }

    public function testSyncWriteRefreshesCatalogFingerprintAndRecordsLiteLlmOwnership(): void
    {
        $catalog = null;
        foreach (ModelCatalog::all() as $row) {
            $mode = is_array($row['json'] ?? null) ? ($row['json']['pricing_mode'] ?? 'per_token') : 'per_token';
            if ('OpenAI' === ($row['service'] ?? null) && 'chat' === ($row['tag'] ?? null) && 'per_token' === $mode) {
                $catalog = $row;
                break;
            }
        }
        self::assertIsArray($catalog);

        $model = new Model();
        $model->setService((string) $catalog['service'])
            ->setName((string) $catalog['name'])
            ->setTag((string) $catalog['tag'])
            ->setProviderId((string) $catalog['providerId'])
            ->setPriceIn(1.0)
            ->setPriceOut(1.0)
            ->setInUnit((string) $catalog['inUnit'])
            ->setOutUnit((string) $catalog['outUnit'])
            ->setQuality((float) $catalog['quality'])
            ->setRating((float) $catalog['rating'])
            ->setJson(is_array($catalog['json'] ?? null) ? $catalog['json'] : []);

        $id = new \ReflectionProperty(Model::class, 'id');
        $id->setValue($model, (int) $catalog['id']);

        $this->mockLiteLLMResponse([
            (string) $catalog['providerId'] => [
                'input_cost_per_token' => 0.000009,
                'output_cost_per_token' => 0.000019,
                'mode' => 'chat',
                'litellm_provider' => 'openai',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute([]);

        self::assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        self::assertEqualsWithDelta(9.0, $model->getPriceIn(), 0.000001);
        self::assertEqualsWithDelta(19.0, $model->getPriceOut(), 0.000001);

        $json = $model->getJson();
        self::assertSame(CatalogPriceOwnership::PRICE_OWNER_LITELLM, $json[CatalogPriceOwnership::PRICE_OWNER_KEY] ?? null);
        self::assertIsArray($json[CatalogPriceOwnership::CATALOG_PRICE_AT_SYNC_KEY] ?? null);

        $shape = [
            'service' => $model->getService(),
            'name' => $model->getName(),
            'tag' => $model->getTag(),
            'providerId' => $model->getProviderId(),
            'priceIn' => $model->getPriceIn(),
            'inUnit' => $model->getInUnit(),
            'priceOut' => $model->getPriceOut(),
            'outUnit' => $model->getOutUnit(),
            'quality' => $model->getQuality(),
            'rating' => $model->getRating(),
            'json' => $json,
        ];
        self::assertSame(ModelCatalog::fingerprint($shape), $json[ModelCatalog::FINGERPRINT_KEY] ?? null);
        self::assertTrue(CatalogPriceOwnership::shouldKeepLiteLlmPrice($shape, $catalog));
    }

    public function testSummaryLineEndsWithUnmatchedAndIncludesCacheTierCounter(): void
    {
        $this->mockLiteLLMResponse([]);
        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([]);

        $this->commandTester->execute([]);

        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $this->commandTester->getDisplay()) ?? '';
        $this->assertMatchesRegularExpression(
            '/Price sync complete:.*cache\/tier drift.*unmatched/s',
            $plain,
        );
        $this->assertMatchesRegularExpression('/unmatched\s*$/m', $plain);
    }

    public function testModeMismatchImageIsReportedNotDrift(): void
    {
        // dall-e-3 is per_token in the catalog, LiteLLM flat per_image → mode
        // mismatch (structural), reported but never counted as drift.
        $model = $this->createModelMock('openai', 'dall-e-3', 0.0, 0.0);

        $this->mockLiteLLMResponse([
            'dall-e-3' => [
                'mode' => 'image_generation',
                'output_cost_per_image' => 0.04,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Pricing-mode mismatch', $output);
        $this->assertStringContainsString('litellm=per_image', $output);
    }

    public function testTokenBasedImageGenFallsBackToTokenPricing(): void
    {
        $model = $this->createModelMock('openai', 'gpt-image-1', 0.0, 0.0);

        $this->mockLiteLLMResponse([
            'gpt-image-1' => [
                'mode' => 'image_generation',
                'input_cost_per_token' => 0.000010,
                'output_cost_per_token' => 0.000040,
                'output_cost_per_image' => 0.04,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->em->expects($this->once())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('per1M', $this->commandTester->getDisplay());
    }

    public function testFailOnDriftReturnsDriftExitCodeWhenPricesDiffer(): void
    {
        $model = $this->createModelMock('openai', 'gpt-4o', 3.0, 15.0);

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000020,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        // Exit code 2 = drift detected (distinct from generic failure).
        $this->assertSame(2, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('Price drift detected', $this->commandTester->getDisplay());
    }

    public function testFailOnDriftSucceedsWhenNoDrift(): void
    {
        // DB already at LiteLLM price → no drift.
        $model = $this->createModelMock('openai', 'gpt-4o', 5.0, 20.0);

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'input_cost_per_token' => 0.000005,
                'output_cost_per_token' => 0.000020,
                'mode' => 'chat',
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
    }

    public function testFailOnDriftIgnoresModeMismatch(): void
    {
        // A per_token catalog model that LiteLLM reports as flat per_image is a
        // structural mode mismatch — permanent, so it must NEVER fail the drift gate
        // (otherwise the scheduled CI would be red forever).
        $model = $this->createModelMock('openai', 'dall-e-3', 0.0, 0.0);

        $this->mockLiteLLMResponse([
            'dall-e-3' => [
                'mode' => 'image_generation',
                'output_cost_per_image' => 0.04,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
    }

    /**
     * A gateway resells an upstream model under the upstream's own id, so
     * A2Agent's `deepseek-v4-pro` collides with LiteLLM's top-level
     * `deepseek-v4-pro` — DeepSeek's first-party rate. The two are different
     * products at different prices, and comparing them flagged a row that
     * matches its official page ($0.261/$0.522, a2agent.me/models).
     */
    public function testBareIdAtAForeignVendorIsNotMatched(): void
    {
        $model = $this->createModelMock('A2Agent', 'deepseek-v4-pro', 0.261, 0.522, 362);

        $this->mockLiteLLMResponse([
            'deepseek-v4-pro' => [
                'litellm_provider' => 'deepseek',
                'mode' => 'chat',
                'input_cost_per_token' => 0.00000132,
                'output_cost_per_token' => 0.00000396,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('A2Agent/deepseek-v4-pro (ID 362)', $output);
        $this->assertStringContainsString('at vendor "deepseek", not ours', $output);
        $this->assertStringContainsString('1 unmatched', $output);
        $this->assertStringNotContainsString('[DRY-RUN]', $output);
    }

    public function testBareIdAtTheSameVendorStillDrifts(): void
    {
        $model = $this->createModelMock('OpenAI', 'gpt-4o', 3.0, 15.0);

        $this->mockLiteLLMResponse([
            'gpt-4o' => [
                'litellm_provider' => 'openai',
                'mode' => 'chat',
                'input_cost_per_token' => 0.0000025,
                'output_cost_per_token' => 0.00001,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('[DRY-RUN] gpt-4o', $this->commandTester->getDisplay());
    }

    /**
     * Google's bare ids are attributed to the `vertex_ai-*` families rather than
     * to a plain "google", so the vendor aliases match as a prefix.
     */
    public function testBareIdMatchesGooglesVertexAiFamilies(): void
    {
        $model = $this->createModelMock('Google', 'gemini-2.5-pro', 1.25, 10.0);

        $this->mockLiteLLMResponse([
            'gemini-2.5-pro' => [
                'litellm_provider' => 'vertex_ai-language-models',
                'mode' => 'chat',
                'input_cost_per_token' => 0.0000025,
                'output_cost_per_token' => 0.00002,
            ],
        ]);

        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([$model]);
        // @phpstan-ignore-next-line
        $this->priceHistoryRepository->method('findCurrentPrice')->willReturn(null);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $this->assertSame(2, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('[DRY-RUN] gemini-2.5-pro', $this->commandTester->getDisplay());
    }

    /**
     * LiteLLM carries no TrustedTokens row, so a dry run compares it with the
     * provider's own list, and a difference counts like any other.
     */
    public function testARowLiteLLMDoesNotCarryIsComparedWithTheProvidersOwnList(): void
    {
        $this->mockPriceLists();
        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([
            $this->createModelMock('TrustedTokens', 'zai-org/GLM-5.3', 1.6748, 5.0243, 331, ['cache_read_price_per_1M' => 0.335]),
            $this->createModelMock('HuggingFace', 'moonshotai/Kimi-K3:deepinfra', 2.85, 14.25, 328),
            $this->createModelMock('Higgsfield', 'reve/text-to-image', 1.0, 1.0, 305),
        ]);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $display = $this->commandTester->getDisplay();
        $this->assertSame(2, $this->commandTester->getStatusCode());
        $this->assertStringContainsString('HuggingFace/moonshotai/Kimi-K3:deepinfra (ID 328) — cache read: catalog 1.425000 (effective, fallback 0.5x) vs litellm 0.285000', $display);
        $this->assertStringContainsString('Price sync complete: 0 updated, 0 non-per-token drift, 1 cache/tier drift', $display, 'only the Kimi rate differs: the euro figures are the catalog\'s dollars');
        // .github/workflows/price-drift.yml reads this line for its Discord title.
        $this->assertStringContainsString("\n Compared 2 of 3 model prices; 1 have no reference price, 0 are billed in another unit.\n", $display);
    }

    /**
     * The providers' own lists are for the check. A live sync would bill what
     * it writes, so it does not even read them.
     */
    public function testALiveSyncNeverReadsOrWritesFromTheProvidersOwnLists(): void
    {
        $urls = $this->mockPriceLists();
        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([
            $this->createModelMock('TrustedTokens', 'zai-org/GLM-5.3', 9.0, 9.0, 331),
        ]);
        $this->em->expects($this->never())->method('persist');

        $this->commandTester->execute([]);

        $this->assertSame([ModelPriceReferences::LITELLM_URL], $urls->getArrayCopy());
        $this->assertStringContainsString('TrustedTokens/zai-org/GLM-5.3 (ID 331)', $this->commandTester->getDisplay(), 'it stays under "Unmatched"');
    }

    /**
     * The list was read and no longer names the model: nothing to compare, and
     * a hint that the provider dropped it. An id the list never prices (no
     * partner, or a routing policy) stays an ordinary unmatched row.
     */
    public function testARowItsProvidersOwnListDroppedIsNamedApart(): void
    {
        $this->mockPriceLists();
        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([
            $this->createModelMock('TrustedTokens', 'example/dropped-model', 0.2791, 1.6748, 310),
            $this->createModelMock('HuggingFace', 'moonshotai/Kimi-K3:together', 3.0, 15.0, 329),
            $this->createModelMock('HuggingFace', 'moonshotai/Kimi-K3:fastest', 3.0, 15.0, 900),
            $this->createModelMock('HuggingFace', 'BAAI/bge-m3', 0.1, 0.0, 901),
        ]);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $display = $this->commandTester->getDisplay();
        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        // .github/workflows/price-drift.yml cuts this section out by its title.
        $this->assertMatchesRegularExpression('/^Not on the provider\'s own price list .* \(2\)$/m', $display);
        $this->assertMatchesRegularExpression('/\(ID 310\) — not on the provider\'s own price list$.*\(ID 329\).*^Unmatched .* \(2\)$.*\(ID 900\).*\(ID 901\)/ms', $display);
    }

    public function testAProviderListThatIsDownIsReportedAndIsNoDrift(): void
    {
        $this->mockPriceLists(down: HuggingFaceRouterPins::MODELS_URL);
        // @phpstan-ignore-next-line
        $this->modelRepository->method('findAll')->willReturn([
            $this->createModelMock('HuggingFace', 'moonshotai/Kimi-K3:deepinfra', 2.85, 14.25, 328),
        ]);

        $this->commandTester->execute(['--dry-run' => true, '--fail-on-drift' => true]);

        $display = $this->commandTester->getDisplay();
        $this->assertSame(Command::SUCCESS, $this->commandTester->getStatusCode());
        // .github/workflows/price-drift.yml cuts this section out by its title.
        $this->assertMatchesRegularExpression('/^Price list not loaded .*\n-+\n\n \* '.preg_quote(HuggingFaceRouterPins::MODELS_URL, '/').' — down$/m', $display);
        $this->assertStringContainsString('Compared 0 of 1 model prices', $display);
        $this->assertStringNotContainsString('Not on the provider', $display, 'an unread list says nothing about its rows');
    }

    /**
     * An empty LiteLLM list and one model in each provider's own list.
     *
     * @return \ArrayObject<int, string> the requested URLs, in order
     */
    private function mockPriceLists(?string $down = null): \ArrayObject
    {
        $bodies = [
            ModelPriceReferences::LITELLM_URL => [],
            HuggingFaceRouterPins::MODELS_URL => ['data' => [['id' => 'moonshotai/Kimi-K3', 'providers' => [
                ['provider' => 'deepinfra', 'status' => 'live', 'pricing' => ['input' => 2.85, 'output' => 14.25, 'input_cache_read' => 0.285]],
            ]]]],
            ModelPriceReferences::TRUSTEDTOKENS_URL => ['models' => [['name' => 'zai-org/GLM-5.3', 'default_provider_index' => 0, 'providers' => [
                ['pricing' => ['input' => 0.0000015, 'output' => 0.0000045, 'cache_read' => 3E-7]],
            ]]]],
        ];

        /** @var \ArrayObject<int, string> $urls */
        $urls = new \ArrayObject();
        // @phpstan-ignore-next-line
        $this->httpClient->method('request')->willReturnCallback(function (string $method, string $url) use ($bodies, $down, $urls): ResponseInterface {
            $urls->append($url);
            if ($url === $down) {
                throw new \RuntimeException('down');
            }
            $response = $this->createMock(ResponseInterface::class);
            $response->method('toArray')->willReturn($bodies[$url]);

            return $response;
        });

        return $urls;
    }

    private function mockLiteLLMResponse(array $data): void
    {
        $response = $this->createMock(ResponseInterface::class);
        // @phpstan-ignore-next-line
        $response->method('toArray')->willReturn($data);
        // @phpstan-ignore-next-line
        $this->httpClient->method('request')->willReturn($response);
    }

    /**
     * @param array<string, mixed> $json
     */
    private function createModelMock(
        string $service,
        string $providerId,
        float $priceIn,
        float $priceOut,
        int $id = 1,
        array $json = [],
        bool $retired = false,
    ): Model {
        $model = $this->createMock(Model::class);
        $model->method('getId')->willReturn($id);
        $model->method('isRetired')->willReturn($retired);
        $model->method('getService')->willReturn($service);
        $model->method('getTag')->willReturn('');
        $model->method('getProviderId')->willReturn($providerId);
        $model->method('getPriceIn')->willReturn($priceIn);
        $model->method('getPriceOut')->willReturn($priceOut);
        $model->method('getInUnit')->willReturn('per1M');
        $model->method('getOutUnit')->willReturn('per1M');
        $model->method('getJson')->willReturn($json);

        return $model;
    }

    private function createNonTokenModelMock(
        string $service,
        string $providerId,
        float $priceIn,
        string $inUnit,
        float $priceOut,
        string $outUnit,
        string $mode,
        int $id = 1,
        array $resolutionPrices = [],
    ): Model {
        $json = ['pricing_mode' => $mode];
        if ([] !== $resolutionPrices) {
            $json['resolution_prices'] = $resolutionPrices;
        }

        $model = $this->createMock(Model::class);
        $model->method('getId')->willReturn($id);
        $model->method('getService')->willReturn($service);
        $model->method('getTag')->willReturn('');
        $model->method('getProviderId')->willReturn($providerId);
        $model->method('getPriceIn')->willReturn($priceIn);
        $model->method('getPriceOut')->willReturn($priceOut);
        $model->method('getInUnit')->willReturn($inUnit);
        $model->method('getOutUnit')->willReturn($outUnit);
        $model->method('getJson')->willReturn($json);

        return $model;
    }
}
