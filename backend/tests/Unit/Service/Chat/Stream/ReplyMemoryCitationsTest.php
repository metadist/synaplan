<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\GuestSession;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Entity\WidgetSession;
use App\Repository\UserMemoryRepository;
use App\Service\Chat\Stream\ReplyMemoryCitations;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamSavedContext;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Memory\MemoryCitationFilter;
use App\Service\Project\ProjectMemoryWall;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * #3527: what a web chat reply keeps of its `[Memory:ID]` citations when it
 * is stored, and for which turns no memory is looked up at all.
 */
final class ReplyMemoryCitationsTest extends TestCase
{
    private const USER_ID = 7;
    private const DELETED = 1796649562357527;

    /**
     * The reply repeats what a deleted memory said. Without the citation
     * nothing shows that, so the reply carries the mark that keeps it out
     * of the digests and of another chat's tail.
     */
    public function testAReplyThatLosesACitationIsMarked(): void
    {
        $reply = new Message();

        $text = $this->citations($this->storing([]))->settle(
            $reply,
            'Deine Lieblingsfarbe ist Teal. [Memory:'.self::DELETED.'] Du wohnst in Münster. [Memory:42]',
            $this->turn(),
            $this->question(),
            ['memories' => [['id' => 42]]],
        );

        self::assertSame('Deine Lieblingsfarbe ist Teal. Du wohnst in Münster. [Memory:42]', $text);
        self::assertSame('1', $reply->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
    }

    /**
     * A citation the model wrote only in its scratchpad was never shown.
     * It is taken out like any other, and the answer the person read holds:
     * the reply is not marked.
     */
    public function testACitationOnlyInTheScratchpadLeavesTheReplyUnmarked(): void
    {
        $reply = new Message();

        $text = $this->citations($this->storing([]))->settle(
            $reply,
            '<think>Früher stand da Teal [Memory:'.self::DELETED.'].</think>Du wohnst in Münster. [Memory:42]',
            $this->turn(),
            $this->question(),
            ['memories' => [['id' => 42]]],
        );

        self::assertSame('<think>Früher stand da Teal.</think>Du wohnst in Münster. [Memory:42]', $text);
        self::assertNull($reply->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
    }

    /**
     * A reply can state a memory without citing it. It notes which memories
     * its turn had in the prompt, each with the time of its last change as
     * the turn read it, so that it can be kept out of other chats once one
     * of them is deleted, or once one it cites was changed after that time.
     */
    public function testAReplyNotesTheMemoriesItsTurnHadInThePrompt(): void
    {
        $reply = new Message();
        $loaded = ['memories' => [['id' => 1796649562357527, 'value' => 'Grün', 'updated' => 1_800_000_000], ['id' => '42'], ['key' => 'no id'], 'not a memory']];

        $text = $this->citations($this->storing([]))->settle($reply, 'Deine Lieblingsfarbe ist Grün.', $this->turn(), $this->question(), $loaded);

        self::assertSame('Deine Lieblingsfarbe ist Grün.', $text);
        self::assertSame('1796649562357527:1800000000,42', $reply->getMeta(MessageMeta::KEY_MEMORIES_LOADED));
        self::assertNull($reply->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));

        $none = new Message();
        $this->citations($this->storing([]))->settle($none, 'Hallo.', $this->turn(), $this->question(), []);
        self::assertNull($none->getMeta(MessageMeta::KEY_MEMORIES_LOADED));
    }

    public function testAReplyWhoseCitationsAllHoldIsNotMarked(): void
    {
        $reply = new Message();

        $text = $this->citations($this->storing([42]))->settle($reply, 'Du wohnst in Münster. [Memory:42]', $this->turn(), $this->question(), []);

        self::assertSame('Du wohnst in Münster. [Memory:42]', $text);
        self::assertNull($reply->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
    }

    /**
     * A widget visitor and a guest write as an account that is not theirs.
     * Whether a citation they made the model write stays in the reply must
     * not tell them which memories that account has. A turn with memories
     * switched off read none, so it is not checked against them either.
     */
    #[DataProvider('turnsThatReadNoMemories')]
    public function testATurnThatReadNoMemoriesLooksNoneUp(StreamCaller $caller, StreamTurnOptions $options): void
    {
        $memories = $this->createMock(UserMemoryRepository::class);
        $memories->expects(self::never())->method('findActiveChangeTimes');
        $reply = new Message();

        $text = $this->citations($memories)->settle($reply, 'Teal. [Memory:'.self::DELETED.']', $this->turn($caller, $options), $this->question(), ['memories' => [['id' => 42]]]);

        self::assertSame('Teal. [Memory:'.self::DELETED.']', $text);
        self::assertNull($reply->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
        self::assertNull($reply->getMeta(MessageMeta::KEY_MEMORIES_LOADED));
    }

    /**
     * @return iterable<string, array{StreamCaller, StreamTurnOptions}>
     */
    public static function turnsThatReadNoMemories(): iterable
    {
        $off = new User();
        $off->setUserDetails(['memories_enabled' => false]);

        yield 'a widget visitor' => [new StreamCaller(new User(), 'en', widgetSession: new WidgetSession()), new StreamTurnOptions()];
        yield 'a guest' => [new StreamCaller(new User(), 'en', guestSession: new GuestSession()), new StreamTurnOptions()];
        yield 'memories switched off for the turn' => [new StreamCaller(new User(), 'en'), new StreamTurnOptions(savedContext: new StreamSavedContext(disableMemories: true))];
        yield 'memories switched off by the person' => [new StreamCaller($off, 'en'), new StreamTurnOptions()];
    }

    public function testWithoutAFilterTheTextStaysAsItIs(): void
    {
        $reply = new Message();

        self::assertSame('Teal. [Memory:42]', (new ReplyMemoryCitations())->settle($reply, 'Teal. [Memory:42]', $this->turn(), $this->question(), ['memories' => [['id' => 7]]]));
        self::assertNull($reply->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
        self::assertSame('7', $reply->getMeta(MessageMeta::KEY_MEMORIES_LOADED));
    }

    private function citations(UserMemoryRepository $memories): ReplyMemoryCitations
    {
        return new ReplyMemoryCitations(new MemoryCitationFilter($memories, $this->createStub(ProjectMemoryWall::class), new NullLogger()));
    }

    /**
     * @param list<int> $stored the memories the account has
     */
    private function storing(array $stored): UserMemoryRepository
    {
        $memories = $this->createStub(UserMemoryRepository::class);
        $memories->method('findActiveChangeTimes')->willReturn(array_fill_keys($stored, 1));

        return $memories;
    }

    private function turn(?StreamCaller $caller = null, ?StreamTurnOptions $options = null): StreamTurnRequest
    {
        return new StreamTurnRequest(
            caller: $caller ?? new StreamCaller(new User(), 'en'),
            chatId: '3',
            trackId: '4242',
            input: new StreamUserInput('Welche Farbe mag ich?'),
            options: $options ?? new StreamTurnOptions(),
        );
    }

    private function question(): Message
    {
        return (new Message())->setUserId(self::USER_ID);
    }
}
