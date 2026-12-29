<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Chat;

use App\AI\Service\AiFacade;
use App\Entity\Message;
use App\Repository\ChatRepository;
use App\Repository\UserMemoryRepository;
use App\Service\Chat\ProviderTranscriptCapture;
use App\Service\Document\ChatDocumentOutput;
use App\Service\Infrastructure\DatabaseConnectionRelease;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Memory\MemoryCitationFilter;
use App\Service\Message\Chat\ChatPersonalContext;
use App\Service\Message\Chat\ChatReply;
use App\Service\Message\Chat\ChatReplyGenerator;
use App\Service\Message\Chat\ChatTurn;
use App\Service\Project\ProjectMemoryWall;
use App\Tests\Support\ChatOfOnePerson;
use App\Tests\Support\StubConnectionRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * #3527: a buffered answer (mail, messengers, the API) does not cite a
 * memory the account no longer has.
 */
final class ChatReplyGeneratorMemoryCitationTest extends TestCase
{
    public function testASettledAnswerDoesNotCiteAMemoryThatIsGone(): void
    {
        $memories = $this->createMock(UserMemoryRepository::class);
        $memories->expects(self::once())->method('filterActiveIds')->with(7, [99])->willReturn([]);

        [$content, $metadata] = $this->generator($memories)->settle(
            new ChatReply('Deine Lieblingsfarbe ist Teal. [Memory:99] Du wohnst in Münster. [Memory:42]', ['provider' => 'test']),
            $this->turn([['id' => 42, 'key' => 'city', 'value' => 'Münster']]),
        );

        self::assertSame('Deine Lieblingsfarbe ist Teal. Du wohnst in Münster. [Memory:42]', $content);
        self::assertSame(['provider' => 'test'], $metadata);
    }

    public function testAnAnswerThatIsNoTextIsLeftAlone(): void
    {
        $memories = $this->createMock(UserMemoryRepository::class);
        $memories->expects(self::never())->method('filterActiveIds');

        [$content] = $this->generator($memories)->settle(new ChatReply(['parts' => ['[Memory:99]']], []), $this->turn([]));

        self::assertSame(['parts' => ['[Memory:99]']], $content);
    }

    private function generator(UserMemoryRepository $memories): ChatReplyGenerator
    {
        $wall = new ProjectMemoryWall($this->createStub(ChatRepository::class), ChatOfOnePerson::shared());

        return new ChatReplyGenerator(
            $this->createStub(AiFacade::class),
            $this->createStub(ChatDocumentOutput::class),
            new NullLogger(),
            new ProviderTranscriptCapture(),
            new DatabaseConnectionRelease(new StubConnectionRegistry([]), new NullLogger()),
            memoryCitations: new MemoryCitationFilter($memories, $wall, new NullLogger()),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $loaded
     */
    private function turn(array $loaded): ChatTurn
    {
        $message = (new Message())->setUserId(7)->setText('Welche Farbe mag ich?');

        return new ChatTurn(
            $message,
            [],
            [],
            [],
            null,
            null,
            new PerfTimer(),
            personal: new ChatPersonalContext(memories: ['context' => '', 'memories' => $loaded]),
        );
    }
}
