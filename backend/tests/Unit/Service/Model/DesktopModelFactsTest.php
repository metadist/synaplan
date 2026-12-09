<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Model;

use App\Entity\Model;
use App\Service\Model\DesktopModelFacts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DesktopModelFactsTest extends TestCase
{
    public function testARowWithoutAnyFactSaysOnlyThatThePriceIsKnown(): void
    {
        $model = $this->model('NoSuchProvider', 'plain-model')->setQuality(0.0);

        $facts = DesktopModelFacts::of($model);

        $this->assertSame(
            ['priceKnown' => true, 'priceIn' => 0.0, 'priceOut' => 0.0, 'priceInUnit' => 'per1M', 'priceOutUnit' => 'per1M'],
            $facts,
        );
    }

    public function testQualityPricesDescriptionFeaturesAndContextAreCopied(): void
    {
        $model = $this->model('Mistral', 'some-chat-model', [
            'features' => ['vision', 'tool_use', 'vision', ''],
            'meta' => ['context_window' => '128000'],
        ])
            ->setQuality(8.5)
            ->setPriceIn(0.4)
            ->setPriceOut(2.0)
            ->setDescription('  A general chat model.  ');

        $facts = DesktopModelFacts::of($model);

        $this->assertSame(8.5, $facts['quality']);
        $this->assertSame(0.4, $facts['priceIn']);
        $this->assertSame(2.0, $facts['priceOut']);
        $this->assertSame('per1M', $facts['priceInUnit']);
        $this->assertSame('A general chat model.', $facts['description']);
        $this->assertSame(['vision', 'tool_use'], $facts['features']);
        $this->assertSame(128000, $facts['contextWindow']);
    }

    public function testAnImportedRowWithoutAPublishedPriceSendsNoPrices(): void
    {
        $model = $this->model('Mistral', 'imported-model', [
            'meta' => ['import' => ['priceKnown' => false]],
        ]);

        $facts = DesktopModelFacts::of($model);

        $this->assertFalse($facts['priceKnown']);
        $this->assertArrayNotHasKey('priceIn', $facts);
        $this->assertArrayNotHasKey('priceOut', $facts);
        $this->assertArrayNotHasKey('priceInUnit', $facts);
    }

    public function testTheProviderFlagGivesTheCountry(): void
    {
        $facts = DesktopModelFacts::of($this->model('Mistral', 'some-chat-model'));

        $this->assertSame('FR', $facts['country']);
        $this->assertArrayNotHasKey('local', $facts);
    }

    public function testTheRowsOwnJurisdictionWinsOverTheProviderFlag(): void
    {
        $model = $this->model('Mistral', 'hosted-elsewhere', ['meta' => ['jurisdiction' => 'de']]);

        $this->assertSame('DE', DesktopModelFacts::of($model)['country']);
    }

    public function testALocalRowHasNoCountry(): void
    {
        $model = $this->model('Mistral', 'on-our-own-server', ['meta' => ['jurisdiction' => 'local']]);

        $facts = DesktopModelFacts::of($model);

        $this->assertTrue($facts['local']);
        $this->assertArrayNotHasKey('country', $facts);
    }

    public function testALocalProviderIsLocalAndKeepsACountryItsRowNames(): void
    {
        $plain = DesktopModelFacts::of($this->model('Triton', 'own-model'));
        $this->assertTrue($plain['local']);
        $this->assertArrayNotHasKey('country', $plain);

        $placed = DesktopModelFacts::of($this->model('Triton', 'own-model', ['meta' => ['jurisdiction' => 'DE']]));
        $this->assertTrue($placed['local']);
        $this->assertSame('DE', $placed['country']);
    }

    public function testAnUnknownProviderOrAMalformedJurisdictionGivesNoPlace(): void
    {
        $unknownProvider = DesktopModelFacts::of($this->model('NoSuchProvider', 'plain-model'));
        $this->assertArrayNotHasKey('country', $unknownProvider);
        $this->assertArrayNotHasKey('local', $unknownProvider);

        $unknownFlag = DesktopModelFacts::of($this->model('HuggingFace', 'plain-model'));
        $this->assertArrayNotHasKey('country', $unknownFlag);

        $malformed = DesktopModelFacts::of($this->model('NoSuchProvider', 'plain-model', ['meta' => ['jurisdiction' => 'Germany']]));
        $this->assertArrayNotHasKey('country', $malformed);
    }

    /**
     * @param list<string>|null $expected
     */
    #[DataProvider('effortRoutes')]
    public function testEffortLevelsAreListedOnlyWhereTheGatewayPassesALevelOn(string $service, string $providerId, ?array $expected): void
    {
        $model = $this->model($service, $providerId, ['features' => ['reasoning']]);

        $facts = DesktopModelFacts::of($model);

        if (null === $expected) {
            $this->assertArrayNotHasKey('effortLevels', $facts);
            $this->assertArrayNotHasKey('effortDefault', $facts);

            return;
        }
        $this->assertSame($expected, $facts['effortLevels']);
        $this->assertContains($facts['effortDefault'], $expected);
    }

    /**
     * @return iterable<string, array{string, string, list<string>|null}>
     */
    public static function effortRoutes(): iterable
    {
        yield 'Anthropic, extended ladder' => ['Anthropic', 'claude-sonnet-5-5', ['low', 'medium', 'high', 'xhigh', 'max']];
        yield 'Anthropic, adaptive ladder' => ['Anthropic', 'claude-opus-4-6', ['low', 'medium', 'high']];
        yield 'Anthropic, no ladder' => ['Anthropic', 'claude-3-haiku', null];
        yield 'xAI keeps its level off the gateway' => ['xAI', 'grok-4', null];
    }

    public function testAnOpenAiModelListsLevelsOnlyOnTheResponsesRoute(): void
    {
        $reasoning = DesktopModelFacts::effortLevels($this->model('OpenAI', 'gpt-6-astra', ['features' => ['reasoning']]));
        $this->assertNotNull($reasoning);
        $this->assertNotSame([], $reasoning);

        $this->assertNull(DesktopModelFacts::effortLevels($this->model('OpenAI', 'gpt-4o', ['features' => ['reasoning']])));
    }

    public function testAGeminiModelListsLevelsOnlyWhenItTakesAThinkingLevel(): void
    {
        $levels = DesktopModelFacts::effortLevels($this->model('Google', 'gemini-4-carbon', ['features' => ['reasoning']]));
        $this->assertNotNull($levels);

        $this->assertNull(DesktopModelFacts::effortLevels($this->model('Google', 'gemini-2.5-flash', ['features' => ['reasoning']])));
    }

    public function testAModelWithoutTheReasoningFeatureListsNoLevels(): void
    {
        $this->assertNull(DesktopModelFacts::effortLevels($this->model('Anthropic', 'claude-sonnet-5-5')));
    }

    public function testTheAuthoredDefaultLevelIsUsedWhenTheModelAcceptsIt(): void
    {
        $model = $this->model('Anthropic', 'claude-sonnet-5-5', [
            'features' => ['reasoning'],
            'meta' => ['reasoning_effort_default' => 'high'],
        ]);

        $this->assertSame('high', DesktopModelFacts::of($model)['effortDefault']);
    }

    /**
     * @param array<string, mixed> $json
     */
    private function model(string $service, string $providerId, array $json = []): Model
    {
        return (new Model())
            ->setService($service)
            ->setProviderId($providerId)
            ->setName($providerId)
            ->setTag('chat')
            ->setJson($json);
    }
}
