<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Service;

use App\AI\Service\HuggingFaceRouterPins;
use App\AI\Service\ModelProbeResult;
use App\Tests\Support\HuggingFaceRouterStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules that read the HuggingFace router's answers: which ids a list
 * serves, and what the answer about one model says about a pin.
 */
final class HuggingFaceRouterPinsTest extends TestCase
{
    public function testTheListServesEveryLivePartnerAsAPin(): void
    {
        $served = HuggingFaceRouterPins::served(['data' => [
            ['id' => 'moonshotai/Kimi-K2.6', 'providers' => [
                HuggingFaceRouterStub::partner('deepinfra'),
                HuggingFaceRouterStub::partner('Parasail'),
            ]],
        ]]);

        self::assertContains('moonshotai/kimi-k2.6:deepinfra', $served);
        self::assertContains('moonshotai/kimi-k2.6:parasail', $served, 'ids are lowercased, as the listing compares them');
        self::assertContains('moonshotai/kimi-k2.6', $served, 'the model without a partner is served while one is live');
        self::assertContains('moonshotai/kimi-k2.6:fastest', $served, 'a routing policy needs any live partner');
    }

    /**
     * The model library leaves out a host without a price, because nobody
     * can pick it. A pin that already points at it still answers.
     */
    public function testALivePartnerWithoutAPriceIsServed(): void
    {
        $served = HuggingFaceRouterPins::served(['data' => [
            ['id' => 'moonshotai/Kimi-K2.6', 'providers' => [HuggingFaceRouterStub::partner('deepinfra', priced: false)]],
        ]]);

        self::assertContains('moonshotai/kimi-k2.6:deepinfra', $served);
    }

    public function testAPartnerThatIsNotLiveIsNotServed(): void
    {
        $served = HuggingFaceRouterPins::served(['data' => [
            ['id' => 'moonshotai/Kimi-K2.5', 'providers' => [
                HuggingFaceRouterStub::partner('deepinfra', status: 'staging'),
                HuggingFaceRouterStub::partner('azure'),
            ]],
            ['id' => 'moonshotai/Kimi-K2', 'providers' => [HuggingFaceRouterStub::partner('deepinfra', status: 'error')]],
        ]]);

        self::assertNotContains('moonshotai/kimi-k2.5:deepinfra', $served);
        self::assertContains('moonshotai/kimi-k2.5:azure', $served);
        self::assertNotContains('moonshotai/kimi-k2', $served, 'a model nobody serves live is not served under any id');
        self::assertNotContains('moonshotai/kimi-k2:fastest', $served);
    }

    /**
     * @param array<mixed> $body
     */
    #[DataProvider('bodiesThatAreNoList')]
    public function testABodyThatIsNoListServesNothing(array $body): void
    {
        self::assertSame([], HuggingFaceRouterPins::served($body));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function bodiesThatAreNoList(): iterable
    {
        yield 'empty object' => [[]];
        yield 'empty list' => [['data' => []]];
        yield 'data is a string' => [['data' => 'maintenance']];
        yield 'an error body' => [['error' => 'Service unavailable']];
        yield 'rows without an id' => [['data' => [['providers' => [HuggingFaceRouterStub::partner('deepinfra')]]]]];
        yield 'rows without providers' => [['data' => [['id' => 'moonshotai/Kimi-K2.6'], 'not a row']]];
    }

    public function testTheModelAddressKeepsTheCaseAndDropsTheSuffix(): void
    {
        self::assertSame(
            'https://router.huggingface.co/v1/models/moonshotai/Kimi-K2.6',
            HuggingFaceRouterPins::modelUrl('moonshotai/Kimi-K2.6:deepinfra'),
        );
        self::assertSame(
            'https://router.huggingface.co/v1/models/moonshotai/Kimi-K2.6',
            HuggingFaceRouterPins::modelUrl(' moonshotai/Kimi-K2.6 '),
        );
        self::assertSame('https://router.huggingface.co/v1/models/gpt2', HuggingFaceRouterPins::modelUrl('gpt2:fastest'));
    }

    #[DataProvider('idsThatCannotBeAsked')]
    public function testAnIdThatIsNoModelIdHasNoAddress(string $id): void
    {
        self::assertNull(HuggingFaceRouterPins::modelUrl($id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function idsThatCannotBeAsked(): iterable
    {
        yield 'empty' => [''];
        yield 'only a suffix' => [':deepinfra'];
        yield 'ends in a colon' => ['moonshotai/Kimi-K2.6:'];
        yield 'leaves the models path' => ['../whoami-v2:deepinfra'];
        yield 'three segments' => ['a/b/c:deepinfra'];
        yield 'a query' => ['moonshotai/Kimi-K2.6?x=1:deepinfra'];
        yield 'a space' => ['moonshotai/Kimi K2.6:deepinfra'];
        yield 'a trailing slash' => ['moonshotai/:deepinfra'];
    }

    /**
     * @param list<array<string, mixed>> $providers
     */
    #[DataProvider('answersAboutOneModel')]
    public function testTheVerdictForOneId(string $id, int $status, array $providers, ModelProbeResult $expected): void
    {
        $body = 200 === $status ? ['data' => ['id' => 'moonshotai/Kimi-K2.5', 'providers' => $providers]] : [];

        self::assertSame($expected, HuggingFaceRouterPins::verdict($id, $status, $body));
    }

    /**
     * @return iterable<string, array{string, int, list<array<string, mixed>>, ModelProbeResult}>
     */
    public static function answersAboutOneModel(): iterable
    {
        $others = [HuggingFaceRouterStub::partner('amazon-bedrock'), HuggingFaceRouterStub::partner('azure')];
        $pin = 'moonshotai/Kimi-K2.5:deepinfra';

        yield 'the partner is missing' => [$pin, 200, $others, ModelProbeResult::Gone];
        yield 'the partner is live' => [$pin, 200, [...$others, HuggingFaceRouterStub::partner('deepinfra')], ModelProbeResult::Alive];
        yield 'the partner is live without a price' => [$pin, 200, [HuggingFaceRouterStub::partner('deepinfra', priced: false)], ModelProbeResult::Alive];
        yield 'the partner is listed but not live' => [$pin, 200, [...$others, HuggingFaceRouterStub::partner('deepinfra', status: 'staging')], ModelProbeResult::Gone];
        yield 'the partner is written in another case' => ['moonshotai/Kimi-K2.5:DeepInfra', 200, [HuggingFaceRouterStub::partner('deepinfra')], ModelProbeResult::Alive];
        yield 'nobody serves the model' => [$pin, 200, [], ModelProbeResult::Gone];
        yield 'the router does not know the model of a pin' => [$pin, 404, [], ModelProbeResult::Gone];
        yield 'a policy needs any live partner' => ['moonshotai/Kimi-K2.5:cheapest', 200, $others, ModelProbeResult::Alive];
        yield 'a policy with no live partner' => ['moonshotai/Kimi-K2.5:fastest', 200, [], ModelProbeResult::Gone];
        yield 'the model without a partner' => ['moonshotai/Kimi-K2.5', 200, $others, ModelProbeResult::Alive];
        yield 'an id without a suffix the chat router does not know' => ['BAAI/bge-m3', 404, [], ModelProbeResult::Inconclusive];
        yield 'rate limited' => [$pin, 429, [], ModelProbeResult::Inconclusive];
        yield 'the router is down' => [$pin, 503, [], ModelProbeResult::Inconclusive];
        yield 'a redirect' => [$pin, 302, [], ModelProbeResult::Inconclusive];
        yield 'not allowed' => [$pin, 403, [], ModelProbeResult::Inconclusive];
    }

    public function testEveryLivePartnerWithAPriceIsPricedUnderItsPin(): void
    {
        $prices = HuggingFaceRouterPins::prices(['data' => [
            ['id' => 'moonshotai/Kimi-K2.6', 'providers' => [
                HuggingFaceRouterStub::partner('DeepInfra'),
                HuggingFaceRouterStub::partner('novita', priced: false),
                HuggingFaceRouterStub::partner('azure', status: 'staging'),
            ]],
        ]]);

        self::assertSame(
            ['moonshotai/Kimi-K2.6:deepinfra' => ['input' => 0.75, 'output' => 3.5, 'cache_read' => 0.0, 'cache_write' => 0.0]],
            $prices,
            'the model keeps its case, and neither a partner without a price nor one that is not live has one',
        );
        self::assertSame([], HuggingFaceRouterPins::prices(['error' => 'no list']));
    }

    /**
     * A 200 that does not name the model's partners says nothing, and must
     * not read as "no partner serves it".
     *
     * @param array<mixed> $body
     */
    #[DataProvider('answersWithoutPartners')]
    public function testA200WithoutTheModelsPartnersIsOpen(array $body): void
    {
        self::assertSame(
            ModelProbeResult::Inconclusive,
            HuggingFaceRouterPins::verdict('moonshotai/Kimi-K2.5:deepinfra', 200, $body),
        );
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function answersWithoutPartners(): iterable
    {
        yield 'empty body' => [[]];
        yield 'data is a list of models' => [['data' => [['id' => 'moonshotai/Kimi-K2.5']]]];
        yield 'no providers key' => [['data' => ['id' => 'moonshotai/Kimi-K2.5']]];
        yield 'providers is a string' => [['data' => ['id' => 'moonshotai/Kimi-K2.5', 'providers' => 'none']]];
    }
}
