<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\Tools\AnthropicServerTools;
use App\AI\Messages\Tools\SearchHitPassages;
use App\AI\Messages\Tools\WebFetchBudget;
use App\AI\Messages\Tools\WebSearchTool;
use App\Plug\WebSearch\SearchResultSet;
use App\Service\Search\BraveSearchService;
use App\Service\Tool\Execution\ToolLimits;
use App\Tests\Support\WebSearchGatewayFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class WebSearchToolTest extends TestCase
{
    public function testDeclarationIsAnExecutableToolWithAQuerySchema(): void
    {
        $declaration = $this->tool($this->createStub(BraveSearchService::class))->declaration();

        self::assertSame(WebSearchTool::NAME, $declaration['name']);
        self::assertSame('object', $declaration['input_schema']['type']);
        self::assertArrayHasKey('query', $declaration['input_schema']['properties']);
        self::assertSame(['query'], $declaration['input_schema']['required']);
    }

    public function testExecuteReturnsFormattedResults(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $legacy = [
            'query' => 'ecb interest rate',
            'results' => [['title' => 'ECB', 'url' => 'https://example.test/ecb']],
            'query_metadata' => ['total' => 1],
        ];
        $brave->expects($this->once())
            ->method('search')
            ->with('ecb interest rate', ['count' => 3, 'search_lang' => 'de', 'country' => 'de', 'freshness' => 'pw'])
            ->willReturn($legacy);

        $result = $this->tool($brave)->execute([
            'query' => 'ecb interest rate',
            'max_results' => 3,
            'language' => 'de',
            'freshness' => 'pw',
        ]);

        self::assertFalse($result['isError']);
        self::assertSame(SearchResultSet::fromLegacyArray($legacy)->formatForAi(), $result['text']);
        self::assertSame(1, $result['resultCount']);
    }

    public function testMaxResultsIsClamped(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->expects($this->once())
            ->method('search')
            ->with('anything', ['count' => 10])
            ->willReturn(['query' => 'anything', 'results' => []]);

        $this->tool($brave)->execute(['query' => 'anything', 'max_results' => 500]);
    }

    public function testSearchFailureBecomesAnErrorResultInsteadOfAnException(): void
    {
        $brave = $this->createStub(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->method('search')->willThrowException(new \RuntimeException('Brave Search API returned status code: 429'));

        $result = $this->tool($brave)->execute(['query' => 'anything']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('429', $result['text']);
    }

    public function testUnconfiguredProviderIsReportedToTheModel(): void
    {
        $brave = $this->createStub(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(false);

        $result = $this->tool($brave)->execute(['query' => 'anything']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('not configured', $result['text']);
    }

    public function testEmptyQueryIsRejected(): void
    {
        $result = $this->tool($this->createStub(BraveSearchService::class))->execute(['query' => '   ']);

        self::assertTrue($result['isError']);
    }

    /**
     * @return array<string, array{array<string, mixed>, bool, bool}>
     */
    public static function toolDeclarations(): array
    {
        return [
            'anthropic web search server tool' => [['type' => 'web_search_20250305', 'name' => 'web_search'], true, true],
            'later dated revision' => [['type' => 'web_search_20260209', 'name' => 'web_search'], true, true],
            'code execution server tool' => [['type' => 'code_execution_20250825', 'name' => 'code_execution'], true, false],
            'plain client tool' => [['name' => 'Bash', 'input_schema' => ['type' => 'object']], false, false],
            'explicitly typed client tool' => [['type' => 'custom', 'name' => 'Bash', 'input_schema' => ['type' => 'object']], false, false],
            'typed tool that still carries a schema' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'input_schema' => ['type' => 'object']], false, false],
        ];
    }

    /**
     * @param array<string, mixed> $tool
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('toolDeclarations')]
    public function testServerToolClassification(array $tool, bool $isServerTool, bool $isWebSearch): void
    {
        self::assertSame($isServerTool, AnthropicServerTools::isServerToolDeclaration($tool));
        self::assertSame($isWebSearch, AnthropicServerTools::isWebSearch($tool));
    }

    public function testResultsCarryThePassagesOfTheirPagesInTheRoomOfThePageBudget(): void
    {
        $brave = $this->createStub(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $legacy = ['query' => 'hob price', 'results' => [['title' => 'Hob', 'url' => 'https://example.test/hob']]];
        $brave->method('search')->willReturn($legacy);
        $passages = $this->createMock(SearchHitPassages::class);
        $passages->expects($this->once())
            ->method('format')
            ->with($legacy, 'hob price', 40000)
            ->willReturn('results with passages');
        $budget = $this->createMock(WebFetchBudget::class);
        $budget->method('textChars')->willReturn(40000);
        $budget->expects($this->never())->method('claim');

        $result = $this->tool($brave, $passages)->execute(['query' => 'hob price'], $budget);

        self::assertFalse($result['isError']);
        self::assertSame('results with passages', $result['text']);
        self::assertSame(1, $result['resultCount']);
    }

    public function testWithoutAPageBudgetThePassagesTakeTheStandardRoom(): void
    {
        $brave = $this->createStub(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->method('search')->willReturn(['query' => 'q', 'results' => [['title' => 'T', 'url' => 'https://example.test/']]]);
        $passages = $this->createMock(SearchHitPassages::class);
        $passages->expects($this->once())->method('format')->with(self::anything(), 'q', ToolLimits::RESULT_CHARS)->willReturn('x');

        self::assertSame('x', $this->tool($brave, $passages)->execute(['query' => 'q'])['text']);
    }

    public function testFailingToReadThePagesStillReturnsThePlainResults(): void
    {
        $brave = $this->createStub(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $legacy = ['query' => 'q', 'results' => [['title' => 'T', 'url' => 'https://example.test/']], 'query_metadata' => ['total' => 1]];
        $brave->method('search')->willReturn($legacy);
        $passages = $this->createStub(SearchHitPassages::class);
        $passages->method('format')->willThrowException(new \RuntimeException('boom'));

        $result = $this->tool($brave, $passages)->execute(['query' => 'q']);

        self::assertFalse($result['isError']);
        self::assertSame(SearchResultSet::fromLegacyArray($legacy)->formatForAi(), $result['text']);
    }

    public function testASearchErrorReadsNoPage(): void
    {
        $brave = $this->createStub(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->method('search')->willThrowException(new \RuntimeException('Brave Search API returned status code: 500'));
        $passages = $this->createMock(SearchHitPassages::class);
        $passages->expects($this->never())->method('format');

        $result = $this->tool($brave, $passages)->execute(['query' => 'anything']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('500', $result['text']);
    }

    public function testTheDeclarationNamesThePassagesAndWebFetch(): void
    {
        $description = $this->tool($this->createStub(BraveSearchService::class))->declaration()['description'];

        self::assertStringContainsString('passages', $description);
        self::assertStringContainsString('web_fetch', $description);
    }

    private function tool(BraveSearchService $brave, ?SearchHitPassages $passages = null): WebSearchTool
    {
        return new WebSearchTool(WebSearchGatewayFactory::fromBrave($brave), new NullLogger(), $passages);
    }
}
