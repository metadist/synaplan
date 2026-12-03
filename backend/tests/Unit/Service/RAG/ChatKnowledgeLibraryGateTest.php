<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\RAG;

use App\Repository\LibraryFileNameQuery;
use App\Service\File\LibraryFileMentions;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\RAG\ChatKnowledgeContextLoader;
use App\Service\RAG\VectorSearchService;
use App\Service\RAG\VectorStorage\DTO\RagScope;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ChatKnowledgeLibraryGateTest extends TestCase
{
    private const QUESTION = 'steht in meinen Dokumenten Änderungsauftrag';

    public function testAChatThatNamesALibraryDocumentSearchesIt(): void
    {
        self::assertTrue($this->loader()->shouldSearch(null, self::QUESTION, ['intent' => 'chat'], [], false, 1));
    }

    public function testAChatThatNamesNoDocumentDoesNotSearch(): void
    {
        self::assertFalse($this->loader()->shouldSearch(null, 'Wie wird das Wetter morgen?', ['intent' => 'chat'], [], false, 1));
    }

    public function testAGreetingDoesNotLookUpTheLibrary(): void
    {
        $names = $this->createMock(LibraryFileNameQuery::class);
        $names->expects($this->never())->method('searchableForUser');

        self::assertFalse($this->loader($names)->shouldSearch(null, 'Hallo, danke!', ['intent' => 'chat'], [], false, 1));
    }

    public function testAnAssistantKeepsItsOwnScopesAndKnowledgeCanBeTurnedOff(): void
    {
        $emptyScope = [new RagScope(1, '')];

        self::assertFalse($this->loader()->shouldSearch($emptyScope, self::QUESTION, [], [], false, 1));
        self::assertFalse($this->loader()->shouldSearch(null, self::QUESTION, [], ['disable_knowledge' => true], false, 1));
    }

    /**
     * A caller without the sorter (live voice) asks for the user's library on
     * every real question; a greeting, an assistant and the off switch win.
     */
    public function testACallerWithoutTheSorterSearchesTheLibraryOnARealQuestion(): void
    {
        $ask = [ChatKnowledgeContextLoader::SEARCH_USER_KNOWLEDGE => true];

        self::assertTrue($this->loader()->shouldSearch(null, 'Wann endet mein Mietvertrag?', ['intent' => 'chat'], $ask, false, 1));
        self::assertFalse($this->loader()->shouldSearch(null, 'Hallo, danke!', ['intent' => 'chat'], $ask, false, 1));
        self::assertFalse($this->loader()->shouldSearch([new RagScope(1, '')], 'Wann endet mein Mietvertrag?', [], $ask, false, 1));
        self::assertFalse($this->loader()->shouldSearch(null, 'Wann endet mein Mietvertrag?', [], $ask + ['disable_knowledge' => true], false, 1));
    }

    private function loader(?LibraryFileNameQuery $names = null): ChatKnowledgeContextLoader
    {
        if (null === $names) {
            $names = $this->createStub(LibraryFileNameQuery::class);
            $names->method('searchableForUser')->willReturn([['id' => 480, 'name' => 'Änderungsauftrag.PDF']]);
        }

        return new ChatKnowledgeContextLoader(
            $this->createStub(VectorSearchService::class),
            $this->createStub(KnowledgeContextFormatter::class),
            new NullLogger(),
            new LibraryFileMentions($names),
        );
    }
}
