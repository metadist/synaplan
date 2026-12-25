<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Service;

use App\AI\Service\ModelProbeResult;
use App\AI\Service\OpenRouterServedModels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What OpenRouter's two public answers say about a model id (#4145).
 */
final class OpenRouterServedModelsTest extends TestCase
{
    public function testEveryListedIdIsServedInLowerCaseAndOnce(): void
    {
        $served = OpenRouterServedModels::served(['data' => [
            ['id' => 'z-ai/glm-5.4', 'name' => 'GLM 5.4'],
            ['id' => ' DeepSeek/DeepSeek-V4.1-Flash '],
            ['id' => 'deepseek/deepseek-v4.1-flash:free'],
            ['id' => 'z-ai/glm-5.4'],
        ]]);

        self::assertSame(['z-ai/glm-5.4', 'deepseek/deepseek-v4.1-flash', 'deepseek/deepseek-v4.1-flash:free'], $served);
    }

    /**
     * @param array<mixed> $body
     */
    #[DataProvider('bodiesThatAreNoList')]
    public function testABodyThatIsNoModelListServesNothing(array $body): void
    {
        self::assertSame([], OpenRouterServedModels::served($body));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function bodiesThatAreNoList(): iterable
    {
        yield 'empty body' => [[]];
        yield 'an error' => [['error' => ['message' => 'Internal Server Error', 'code' => 500]]];
        yield 'data is text' => [['data' => 'z-ai/glm-5.4']];
        yield 'an empty list' => [['data' => []]];
        yield 'rows without an id' => [['data' => [['name' => 'GLM 5.4'], 'z-ai/glm-5.4', ['id' => 7], ['id' => '  ']]]];
    }

    #[DataProvider('idsARequestCanBeBuiltFrom')]
    public function testTheHostsOfAnIdAreAskedAtItsOwnAddress(string $id, string $expected): void
    {
        self::assertSame($expected, OpenRouterServedModels::endpointsUrl($id));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function idsARequestCanBeBuiltFrom(): iterable
    {
        yield 'lab and model' => ['z-ai/glm-5.4', 'https://openrouter.ai/api/v1/models/z-ai/glm-5.4/endpoints'];
        yield 'a variant' => ['deepseek/deepseek-v4.1-flash:free', 'https://openrouter.ai/api/v1/models/deepseek/deepseek-v4.1-flash:free/endpoints'];
        yield 'a routing suffix' => ['z-ai/glm-5.4:nitro', 'https://openrouter.ai/api/v1/models/z-ai/glm-5.4:nitro/endpoints'];
        yield 'the case the row stores' => [' Meta-Llama/Llama_4 ', 'https://openrouter.ai/api/v1/models/Meta-Llama/Llama_4/endpoints'];
    }

    /**
     * An id no address can be built from is not asked: nothing in it may
     * leave the path it is put into.
     */
    #[DataProvider('idsThatAreNoModelId')]
    public function testAnIdThatIsNoModelIdHasNoAddress(string $id): void
    {
        self::assertNull(OpenRouterServedModels::endpointsUrl($id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function idsThatAreNoModelId(): iterable
    {
        yield 'empty' => [''];
        yield 'a bare name' => ['glm-5.4'];
        yield 'a moving alias' => ['~z-ai/glm-latest'];
        yield 'three parts' => ['z-ai/glm-5.4/endpoints'];
        yield 'a path that climbs' => ['../key'];
        yield 'a dot segment' => ['z-ai/..'];
        yield 'a query' => ['z-ai/glm-5.4?x=1'];
        yield 'a fragment' => ['z-ai/glm-5.4#x'];
        yield 'an encoded slash' => ['z-ai/glm%2F5.4'];
        yield 'a space inside' => ['z-ai/glm 5.4'];
        yield 'two suffixes' => ['z-ai/glm-5.4:free:nitro'];
        yield 'an empty suffix' => ['z-ai/glm-5.4:'];
        yield 'a line break inside' => ["z-ai/glm\n-5.4"];
    }

    /**
     * Gone needs OpenRouter's own 404. Hosts mean the model answers. Every
     * other answer leaves the row as it was.
     *
     * @param array<mixed> $body
     */
    #[DataProvider('answersOfTheHostsAddress')]
    public function testTheVerdictOfTheHostsAddress(int $status, array $body, ModelProbeResult $expected): void
    {
        self::assertSame($expected, OpenRouterServedModels::verdict($status, $body));
    }

    /**
     * @return iterable<string, array{int, array<mixed>, ModelProbeResult}>
     */
    public static function answersOfTheHostsAddress(): iterable
    {
        $hosts = ['data' => ['id' => 'z-ai/glm-5.4', 'endpoints' => [['provider_name' => 'Host 1']]]];

        yield 'hosts' => [200, $hosts, ModelProbeResult::Alive];
        yield 'not found' => [404, [], ModelProbeResult::Gone];
        yield 'a known model without a host' => [200, ['data' => ['id' => 'openrouter/auto', 'endpoints' => []]], ModelProbeResult::Inconclusive];
        yield 'a 200 without the hosts key' => [200, ['data' => ['id' => 'z-ai/glm-5.4']], ModelProbeResult::Inconclusive];
        yield 'a 200 whose data is a list' => [200, ['data' => [['id' => 'z-ai/glm-5.4']]], ModelProbeResult::Inconclusive];
        yield 'a 200 with hosts as text' => [200, ['data' => ['endpoints' => 'many']], ModelProbeResult::Inconclusive];
        yield 'an empty 200' => [200, [], ModelProbeResult::Inconclusive];
        yield 'bad request' => [400, [], ModelProbeResult::Inconclusive];
        yield 'unauthorized' => [401, [], ModelProbeResult::Inconclusive];
        yield 'forbidden' => [403, [], ModelProbeResult::Inconclusive];
        yield 'rate limited' => [429, [], ModelProbeResult::Inconclusive];
        yield 'server error' => [500, [], ModelProbeResult::Inconclusive];
        yield 'a redirect' => [302, $hosts, ModelProbeResult::Inconclusive];
        yield 'a 404 that carries hosts' => [404, $hosts, ModelProbeResult::Gone];
    }
}
