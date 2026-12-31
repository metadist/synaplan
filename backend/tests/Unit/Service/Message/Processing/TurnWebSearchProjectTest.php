<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Processing;

use App\Entity\File;
use App\Entity\Message;
use App\Plug\WebSearch\WebSearchGateway;
use App\Service\Message\AttachmentSearchContextResolver;
use App\Service\Message\Processing\LinkedContentReader;
use App\Service\Message\Processing\TurnStatus;
use App\Service\Message\Processing\TurnWebSearch;
use App\Service\Message\SearchQueryGenerator;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Project\ProjectTurnContext;
use App\Service\Research\UrlContentService;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A chat in a project answers from its files before the web: the sorter's
 * vote alone never sends the question to the search engine.
 */
final class TurnWebSearchProjectTest extends TestCase
{
    private const QUESTION = 'Was sagt die Kanzlei zur Kessler AG?';

    public function testTheSortersVoteDoesNotSearchInAProjectChat(): void
    {
        $webSearch = $this->webSearch(0);
        $queries = $this->createMock(SearchQueryGenerator::class);
        $queries->expects(self::never())->method('generate');

        $result = $this->turn($webSearch, $queries)->run(
            $this->message(self::QUESTION),
            ['topic' => 'general', 'web_search' => true],
            ['tool_internet' => true],
            [ProjectTurnContext::TURN_OPTION => true],
            [],
            new TurnStatus(null, new NullLogger()),
        );

        self::assertNull($result['searchResults']);
        self::assertTrue($result['searchOnRequest'], 'the answering model may still ask once it saw the files');
    }

    public function testTheSameVoteStillSearchesOutsideAProject(): void
    {
        $webSearch = $this->webSearch(1);
        $queries = $this->createStub(SearchQueryGenerator::class);
        $queries->method('generate')->willReturn('Kessler AG');

        $result = $this->turn($webSearch, $queries)->run(
            $this->message(self::QUESTION),
            ['topic' => 'general', 'web_search' => true],
            ['tool_internet' => true],
            [],
            [],
            new TurnStatus(null, new NullLogger()),
        );

        self::assertIsArray($result['searchResults']);
    }

    public function testTheChatToggleSearchesInAProject(): void
    {
        $webSearch = $this->webSearch(1);
        $queries = $this->createStub(SearchQueryGenerator::class);
        $queries->method('generate')->willReturn('Kessler AG Rahmenvertrag');

        $result = $this->turn($webSearch, $queries)->run(
            $this->message(self::QUESTION),
            ['topic' => 'general'],
            [],
            [ProjectTurnContext::TURN_OPTION => true, 'web_search' => true],
            [],
            new TurnStatus(null, new NullLogger()),
        );

        self::assertIsArray($result['searchResults']);
    }

    /** A sentence that asks for the web may be pasted text: in a project chat it sends nothing to the search engine. */
    public function testARequestInWordsDoesNotSearchInAProjectChat(): void
    {
        $queries = $this->createMock(SearchQueryGenerator::class);
        $queries->expects(self::never())->method('generate');

        $result = $this->turn($this->webSearch(0), $queries)->run(
            $this->message('Such im Internet nach der Kessler AG und vergleiche mit unserem Vertrag.'),
            ['topic' => 'general', 'web_search' => true],
            [],
            [ProjectTurnContext::TURN_OPTION => true],
            [],
            new TurnStatus(null, new NullLogger()),
        );

        self::assertNull($result['searchResults']);
    }

    /** Naming what a picture shows is a paid call: a search that is held back needs no name for it. */
    #[TestWith(['Search the web for this', null])]
    #[TestWith(['What is this?', true])]
    public function testAPictureIsNotDescribedForASearchThatIsHeldBack(string $text, ?bool $vote): void
    {
        $pictures = $this->createMock(AttachmentSearchContextResolver::class);
        $pictures->expects(self::never())->method('resolve');

        $result = $this->turn($this->webSearch(0), $this->createStub(SearchQueryGenerator::class), $pictures)->run(
            $this->message($text)->addFile((new File())->setFileName('bike.jpg')),
            ['topic' => 'general', 'web_search' => $vote],
            [],
            [ProjectTurnContext::TURN_OPTION => true],
            [],
            new TurnStatus(null, new NullLogger()),
        );

        self::assertNull($result['searchResults']);
    }

    public function testAPictureIsDescribedForASearchThatThePersonTurnedOn(): void
    {
        $pictures = $this->createMock(AttachmentSearchContextResolver::class);
        $pictures->expects(self::once())->method('resolve')->willReturn('A red bicycle');
        $queries = $this->createMock(SearchQueryGenerator::class);
        $queries->expects(self::once())->method('generate')->with('What is this?', self::anything(), 'A red bicycle')->willReturn('red bicycle');

        $result = $this->turn($this->webSearch(1), $queries, $pictures)->run(
            $this->message('What is this?')->addFile((new File())->setFileName('bike.jpg')),
            ['topic' => 'general'],
            [],
            [ProjectTurnContext::TURN_OPTION => true, 'web_search' => true],
            [],
            new TurnStatus(null, new NullLogger()),
        );

        self::assertIsArray($result['searchResults']);
    }

    public function testTheSameWordsStillSearchOutsideAProject(): void
    {
        $queries = $this->createStub(SearchQueryGenerator::class);
        $queries->method('generate')->willReturn('Kessler AG');

        $result = $this->turn($this->webSearch(1), $queries)->run(
            $this->message('Such im Internet nach der Kessler AG und vergleiche mit unserem Vertrag.'),
            ['topic' => 'general'],
            [],
            [],
            [],
            new TurnStatus(null, new NullLogger()),
        );

        self::assertIsArray($result['searchResults']);
    }

    /** The same question again with a chosen model skips the classifier, which takes the command out of the text. */
    public function testACommandThatStillStandsInTheTextSearchesInAProject(): void
    {
        $queries = $this->createStub(SearchQueryGenerator::class);
        $queries->method('generate')->willReturn('Kessler AG Rahmenvertrag');

        $result = $this->turn($this->webSearch(1), $queries)->run(
            $this->message('/search Kessler AG'),
            ['topic' => 'general'],
            [],
            [ProjectTurnContext::TURN_OPTION => true],
            [],
            new TurnStatus(null, new NullLogger()),
        );

        self::assertIsArray($result['searchResults']);
    }

    /**
     * A search engine that must be asked exactly $searches times.
     */
    private function webSearch(int $searches): WebSearchGateway
    {
        $webSearch = $this->createMock(WebSearchGateway::class);
        $webSearch->method('isEnabled')->willReturn(true);
        $webSearch->expects(self::exactly($searches))->method('search')->willReturn($this->oneResult());

        return $webSearch;
    }

    /**
     * @return array{results: list<array<string, string>>}
     */
    private function oneResult(): array
    {
        return ['results' => [['title' => 'A page', 'url' => 'https://example.test/page', 'description' => 'Text']]];
    }

    private function turn(WebSearchGateway $webSearch, SearchQueryGenerator $queries, ?AttachmentSearchContextResolver $pictures = null): TurnWebSearch
    {
        $urls = $this->createStub(UrlContentService::class);
        $urls->method('extractUrls')->willReturn([]);

        return new TurnWebSearch(
            $webSearch,
            $queries,
            $pictures ?? $this->createStub(AttachmentSearchContextResolver::class),
            new LinkedContentReader($urls, new NullLogger(), $this->createStub(MultitaskRoutingConfig::class)),
            new NullLogger(),
        );
    }

    private function message(string $text): Message
    {
        return (new Message())->setUserId(4)->setText($text);
    }
}
