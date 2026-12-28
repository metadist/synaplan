<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Service;

use App\AI\Service\HuggingFaceRouterPins;
use App\AI\Service\ModelPriceReferences;
use App\Tests\Support\HuggingFaceRouterStub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The providers' own price lists, turned into entries the price sync can
 * compare a catalog row with.
 */
final class ModelPriceReferencesTest extends TestCase
{
    public function testAHuggingFacePinIsPricedByItsOwnPartner(): void
    {
        $lists = self::references(huggingFace: ['data' => [
            ['id' => 'moonshotai/Kimi-K3', 'providers' => [
                [...HuggingFaceRouterStub::partner('together'), 'pricing' => ['input' => 3, 'output' => 15, 'input_cache_read' => 0.3]],
                [...HuggingFaceRouterStub::partner('deepinfra'), 'pricing' => ['input' => 2.85, 'output' => 14.25, 'input_cache_read' => 0.285]],
            ]],
        ]])->providerLists();

        $entry = $lists['entries']['huggingface/moonshotai/Kimi-K3:deepinfra'];
        self::assertSame([2.85, 14.25, 0.285, 0.0], self::perMillion($entry));
        self::assertStringContainsString(HuggingFaceRouterPins::MODELS_URL, $entry['source']);
        self::assertArrayNotHasKey('huggingface/moonshotai/Kimi-K3', $lists['entries'], 'without a partner the router picks the host, so there is no one price');
    }

    /**
     * The euro figures docs/PRICING_MAINTENANCE.md records for two models
     * against the prices the catalog holds for them. 4.50 and 1.50 are the
     * ones that end on half a unit after the conversion.
     */
    public function testTrustedTokensEurosBecomeTheDollarsTheCatalogHolds(): void
    {
        $lists = self::references(trustedTokens: ['models' => [
            self::trustedTokensModel('zai-org/GLM-5.3', 0.0000015, 0.0000045, 3E-7),
            self::trustedTokensModel('Qwen/Qwen3.6-35B-A3B-FP8', 2.5E-7, 0.0000015, 5E-8),
        ]])->providerLists();

        self::assertSame([1.6748, 5.0243, 0.335, 0.0], self::perMillion($lists['entries']['trustedtokens/zai-org/GLM-5.3']));
        self::assertSame([0.2791, 1.6748, 0.0558, 0.0], self::perMillion($lists['entries']['trustedtokens/Qwen/Qwen3.6-35B-A3B-FP8']));
    }

    public function testAModelWithoutAPriceIsLeftOut(): void
    {
        $unpriced = self::trustedTokensModel('auto', 5E-7, 1E-6, 1E-7);
        $unpriced['providers'][0]['pricing'] = ['input' => null, 'output' => null];

        $lists = self::references(trustedTokens: ['models' => [
            $unpriced,
            ['name' => 'no-providers'],
            'no model',
            self::trustedTokensModel('zai-org/GLM-5.3', 0.0000015, 0.0000045, 3E-7),
        ]])->providerLists();

        self::assertArrayHasKey('trustedtokens/zai-org/GLM-5.3', $lists['entries']);
        self::assertArrayNotHasKey('trustedtokens/auto', $lists['entries']);
        self::assertArrayNotHasKey('trustedtokens/no-providers', $lists['entries']);
    }

    public function testAListThatIsDownIsNamedAndTheOtherStillCounts(): void
    {
        $lists = self::references(
            trustedTokens: ['models' => [self::trustedTokensModel('zai-org/GLM-5.3', 0.0000015, 0.0000045, 3E-7)]],
            huggingFaceStatus: 503,
        )->providerLists();

        self::assertSame(['trustedtokens/zai-org/GLM-5.3'], array_keys($lists['entries']));
        self::assertSame(['trustedtokens'], $lists['services']);
        self::assertCount(1, $lists['notLoaded']);
        self::assertStringStartsWith(HuggingFaceRouterPins::MODELS_URL.' — ', $lists['notLoaded'][0]);
        self::assertStringContainsString('503', $lists['notLoaded'][0]);
    }

    /** A list whose shape changed answers 200 and says nothing; that must not read as "compared". */
    public function testAnAnswerThatNamesNoPriceCountsAsNotLoaded(): void
    {
        $lists = self::references(huggingFace: ['data' => []], trustedTokens: ['items' => []])->providerLists();

        self::assertSame([], $lists['entries']);
        self::assertSame([
            HuggingFaceRouterPins::MODELS_URL.' — the answer names no price',
            ModelPriceReferences::TRUSTEDTOKENS_URL.' — the answer names no price',
        ], $lists['notLoaded']);
    }

    /**
     * @param array<mixed> $huggingFace
     * @param array<mixed> $trustedTokens
     */
    private static function references(array $huggingFace = [], array $trustedTokens = [], int $huggingFaceStatus = 200): ModelPriceReferences
    {
        return new ModelPriceReferences(new MockHttpClient(static fn (string $method, string $url): MockResponse => match ($url) {
            HuggingFaceRouterPins::MODELS_URL => self::json($huggingFace, $huggingFaceStatus),
            ModelPriceReferences::TRUSTEDTOKENS_URL => self::json($trustedTokens),
            default => self::json([], 500),
        }));
    }

    /**
     * @param array<mixed> $body
     */
    private static function json(array $body, int $status = 200): MockResponse
    {
        return new MockResponse(
            json_encode($body, \JSON_THROW_ON_ERROR),
            ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']],
        );
    }

    /**
     * One model as TrustedTokens answers it: euros per token, no currency.
     *
     * @return array<string, mixed>
     */
    private static function trustedTokensModel(string $name, float $in, float $out, float $cacheRead): array
    {
        return [
            'name' => $name,
            'default_provider_index' => 0,
            'providers' => [['provider' => 'tng', 'pricing' => ['mode' => 'chat', 'input' => $in, 'output' => $out, 'cache_read' => $cacheRead, 'price_update' => null]]],
        ];
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return list<float> in, out, cache read, cache write in USD per 1M tokens
     */
    private static function perMillion(array $entry): array
    {
        return array_map(
            static fn (string $key): float => round($entry[$key] * 1_000_000, 9),
            ['input_cost_per_token', 'output_cost_per_token', 'cache_read_input_token_cost', 'cache_creation_input_token_cost'],
        );
    }
}
