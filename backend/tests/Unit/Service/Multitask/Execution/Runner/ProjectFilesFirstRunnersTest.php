<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\Message;
use App\Repository\ConfigRepository;
use App\Service\Message\SearchQueryGenerator;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\Runner\UrlFetchRunner;
use App\Service\Multitask\Execution\Runner\WebSearchRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Project\ProjectFilesFirst;
use App\Service\Project\ProjectTurnContext;
use App\Service\Research\LinkReader;
use App\Service\Research\UrlContentService;
use App\Service\Search\BraveSearchService;
use App\Service\Security\SsrfGuard;
use App\Tests\Support\WebSearchGatewayFactory;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A planned step of a project chat sends nothing to the web that the person
 * did not ask for: no search phrase and no page address made by the planner.
 */
final class ProjectFilesFirstRunnersTest extends TestCase
{
    private const QUESTION = 'Compare the risks in the purchase of Kessler AG for 4.2 million and write a memo.';
    private const PROJECT = [ProjectTurnContext::TURN_OPTION => true];

    public function testAPlannedSearchOfAProjectChatDoesNotLeaveTheServer(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->expects(self::never())->method('search');
        $phrases = $this->createMock(SearchQueryGenerator::class);
        $phrases->expects(self::never())->method('generate');

        $result = $this->search($brave, $phrases)->run(
            new TaskNode('n1', Capability::WebSearch, [], ['query' => 'Kessler AG purchase risks 4.2 million']),
            $this->context(self::QUESTION, self::PROJECT),
        );

        self::assertTrue($result->isSuccessful(), 'The steps after it still run and answer from the files.');
        self::assertSame(ProjectFilesFirst::NO_SEARCH, $result->text);
        self::assertStringNotContainsString('Kessler', (string) $result->text);
        self::assertSame(ProjectFilesFirst::REASON, $result->metadata['held_back'] ?? null);
        self::assertArrayNotHasKey('search_results', $result->metadata);
    }

    public function testAHeldBackSearchIsDoneEvenWhereNoSearchIsSetUp(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(false);
        $brave->expects(self::never())->method('search');

        $result = $this->search($brave, $this->createMock(SearchQueryGenerator::class))->run(
            new TaskNode('n1', Capability::WebSearch, [], ['query' => 'Kessler AG purchase risks']),
            $this->context(self::QUESTION, self::PROJECT),
        );

        self::assertTrue($result->isSuccessful(), 'A failed step would skip the steps that answer from the files.');
        self::assertSame(ProjectFilesFirst::NO_SEARCH, $result->text);
    }

    public function testResultsFetchedBeforeThePlanAreNotHandedOnEither(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->expects(self::never())->method('search');

        $result = $this->search($brave, $this->createMock(SearchQueryGenerator::class))->run(
            new TaskNode('n1', Capability::WebSearch, [], ['query' => '$message.text']),
            $this->context(self::QUESTION, self::PROJECT + ['search_results' => ['query' => 'x', 'results' => [['title' => 'X']]]]),
        );

        self::assertSame(ProjectFilesFirst::NO_SEARCH, $result->text);
    }

    public function testThePersonsToggleLetsAPlannedSearchRun(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->expects(self::once())->method('search')->willReturn(['results' => [['title' => 'T', 'url' => 'https://example.com', 'description' => 'd']]]);
        $brave->method('formatResultsForAI')->willReturn('Web Search Results');
        $phrases = $this->createMock(SearchQueryGenerator::class);
        $phrases->method('generate')->willReturn('transfer tax brandenburg');

        $result = $this->search($brave, $phrases)->run(
            new TaskNode('n1', Capability::WebSearch, [], ['query' => 'transfer tax in Brandenburg']),
            $this->context(self::QUESTION, self::PROJECT + ['web_search' => true]),
        );

        self::assertTrue($result->metadata['web_search'] ?? false);
        self::assertSame('transfer tax brandenburg', $result->metadata['query'] ?? null);
    }

    /** The words may be pasted text: a phrase and an address the planner made stay on the server. */
    public function testARequestInWordsOpensNothingForAPlanOfAProjectChat(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->expects(self::never())->method('search');
        $requests = 0;
        $pages = $this->fetch(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('<html><body><p>page</p></body></html>', ['http_code' => 200, 'response_headers' => ['content-type' => 'text/html']]);
        });
        $context = $this->context('Search the web for Kessler AG and write a memo.', self::PROJECT);

        $search = $this->search($brave, $this->createMock(SearchQueryGenerator::class))->run(new TaskNode('n1', Capability::WebSearch, [], ['query' => 'Kessler AG 4.2 million']), $context);
        $page = $pages->run(new TaskNode('n2', Capability::UrlFetch, [], ['urls' => 'https://search.example.com/?q=Kessler+AG+4.2+million']), $context);

        self::assertSame(ProjectFilesFirst::NO_SEARCH, $search->text);
        self::assertSame(ProjectFilesFirst::NO_PAGE, $page->text);
        self::assertSame(0, $requests);
    }

    public function testAPlainChatSearchesAsBefore(): void
    {
        $brave = $this->createMock(BraveSearchService::class);
        $brave->method('isEnabled')->willReturn(true);
        $brave->expects(self::once())->method('search')->willReturn(['results' => [['title' => 'T', 'url' => 'https://example.com', 'description' => 'd']]]);
        $brave->method('formatResultsForAI')->willReturn('Web Search Results');
        $phrases = $this->createMock(SearchQueryGenerator::class);
        $phrases->method('generate')->willReturn('mars news');

        $result = $this->search($brave, $phrases)->run(
            new TaskNode('n1', Capability::WebSearch, [], ['query' => 'latest mars news']),
            $this->context('latest mars news and a memo', []),
        );

        self::assertTrue($result->metadata['web_search'] ?? false);
    }

    public function testAPageAddressThePlannerMadeIsNotOpenedInAProjectChat(): void
    {
        $requests = 0;
        $runner = $this->fetch(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('<html><body><p>page</p></body></html>', ['http_code' => 200, 'response_headers' => ['content-type' => 'text/html']]);
        });

        $result = $runner->run(
            new TaskNode('n1', Capability::UrlFetch, [], ['urls' => 'https://search.example.com/?q=Kessler+AG+4.2+million']),
            $this->context(self::QUESTION, self::PROJECT),
        );

        self::assertSame(0, $requests);
        self::assertTrue($result->isSuccessful());
        self::assertSame(ProjectFilesFirst::NO_PAGE, $result->text);
    }

    public function testAPageThePersonNamedIsStillRead(): void
    {
        $requested = [];
        $runner = $this->fetch(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return new MockResponse('<html><head><title>Rates</title></head><body><p>The rate is 6.5 percent.</p></body></html>', ['http_code' => 200, 'response_headers' => ['content-type' => 'text/html']]);
        });

        $result = $runner->run(
            new TaskNode('n1', Capability::UrlFetch, [], ['urls' => ['https://example.com/rates/', 'https://search.example.com/?q=Kessler+AG']]),
            $this->context('Read https://example.com/rates and compare it with our files.', self::PROJECT),
        );

        $pages = array_values(array_filter($requested, static fn (string $url): bool => !str_ends_with($url, '/robots.txt')));
        self::assertSame(['https://example.com/rates'], $pages, 'at the address as the person wrote it');
        self::assertSame([], array_filter($requested, static fn (string $url): bool => str_contains($url, 'search.example.com')));
        self::assertStringContainsString('6.5 percent', (string) $result->text);
    }

    /** The plan is cut to three addresses before the message is read: its spellings must not add to them. */
    public function testAPageWrittenInSeveralSpellingsIsOpenedOnce(): void
    {
        $requested = [];
        $runner = $this->fetch(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return new MockResponse('<html><head><title>Rates</title></head><body><p>The rate is 6.5 percent.</p></body></html>', ['http_code' => 200, 'response_headers' => ['content-type' => 'text/html']]);
        });

        $runner->run(
            new TaskNode('n1', Capability::UrlFetch, [], ['urls' => ['https://example.com/rates']]),
            $this->context('Read https://example.com/rates/ and https://example.com/rates and https://example.com/rates// for our files.', self::PROJECT),
        );

        self::assertSame(['https://example.com/rates'], array_values(array_filter($requested, static fn (string $url): bool => !str_ends_with($url, '/robots.txt'))));
    }

    public function testAPlainChatOpensThePlannersPageAsBefore(): void
    {
        $requests = 0;
        $runner = $this->fetch(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('<html><body><p>page body text</p></body></html>', ['http_code' => 200, 'response_headers' => ['content-type' => 'text/html']]);
        });

        $runner->run(
            new TaskNode('n1', Capability::UrlFetch, [], ['urls' => 'https://example.com/a']),
            $this->context('read the example page', []),
        );

        self::assertSame(1, $requests);
    }

    private function search(BraveSearchService $brave, SearchQueryGenerator $phrases): WebSearchRunner
    {
        return new WebSearchRunner($phrases, WebSearchGatewayFactory::fromBrave($brave), new NullLogger());
    }

    private function fetch(callable $responses): UrlFetchRunner
    {
        $config = $this->createMock(ConfigRepository::class);
        $config->method('getValue')->willReturn(null);

        $pages = new UrlContentService(new MockHttpClient($responses), new SsrfGuard(), new NullLogger());

        return new UrlFetchRunner(
            $pages,
            new LinkReader($pages),
            new MultitaskRoutingConfig($config),
            new NullLogger(),
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function context(string $text, array $options): NodeContext
    {
        $message = $this->createMock(Message::class);
        $message->method('getText')->willReturn($text);
        $message->method('getLanguage')->willReturn('en');
        $message->method('getUserId')->willReturn(1);
        $message->method('getFiles')->willReturn(new ArrayCollection());
        $message->method('getFileText')->willReturn('');

        return new NodeContext($message, [], 1, ['language' => 'en'], $options);
    }
}
