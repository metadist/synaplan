<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Digest;

use App\Entity\Message;
use App\Repository\OtherChatTailRepository;
use App\Repository\UserMemoryRepository;
use App\Service\Digest\GoneMemoryQuotes;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * #3527: an answer that was written from a memory the account deleted or
 * changed since must not be quoted into another chat. It states a value
 * that no longer holds.
 */
final class GoneMemoryQuotesTest extends TestCase
{
    private const USER_ID = 7;
    private const STORED = 1796649562357527;
    private const DELETED = 1796649500000001;

    /** When the stored memory was last changed, and the moments an answer is written before and after it. */
    private const CHANGED = 1_800_000_000;
    private const BEFORE = self::CHANGED - 60;
    private const AFTER = self::CHANGED + 60;

    public function testAMessageThatCitesADeletedMemoryIsFound(): void
    {
        $gone = $this->quotes()->among(self::USER_ID, [
            $this->answer(31, 'Deine Lieblingsfarbe ist Teal [Memory:'.self::DELETED.'].'),
            $this->answer(32, 'Du trinkst gern Tee [Memory:'.self::STORED.'].'),
            $this->answer(33, 'Du wohnst in Köln.'),
        ]);

        self::assertSame([31 => true], $gone);
    }

    public function testOneDeletedMemoryAmongSeveralIsEnough(): void
    {
        $gone = $this->quotes()->among(self::USER_ID, [
            $this->answer(31, 'Tee [Memory:'.self::STORED.'] und Teal [Memory: '.self::DELETED.'].'),
        ]);

        self::assertSame([31 => true], $gone);
    }

    /**
     * The memory is still there, but the person changed it after the answer
     * was written. The turn that would quote the answer may not have the
     * memory in its prompt, so nothing would set the old value right. An
     * answer stored in the second of the change may be from before it.
     */
    public function testAnAnswerWrittenBeforeItsMemoryWasChangedIsFound(): void
    {
        $gone = $this->quotes()->among(self::USER_ID, [
            $this->answer(31, 'Du trinkst gern Kaffee [Memory:'.self::STORED.'].', self::BEFORE),
            $this->answer(32, 'Du trinkst gern Tee [Memory:'.self::STORED.'].', self::AFTER),
            $this->answer(33, 'Du trinkst gern Kaffee [Memory:'.self::STORED.'].', self::CHANGED),
        ]);

        self::assertSame([31 => true, 33 => true], $gone);
    }

    /**
     * A reply notes each memory of its turn as the turn read it. A memory
     * that was changed while the reply was written is noted with its
     * earlier time: the reply states the value from before, though it was
     * stored after the change.
     */
    public function testAReplyThatReadItsMemoryBeforeTheChangeIsFoundWhateverItsOwnTime(): void
    {
        $gone = $this->quotes([
            31 => self::STORED.':'.self::BEFORE,
            32 => self::STORED.':'.self::CHANGED,
            33 => self::STORED.':'.self::CHANGED,
        ])->among(self::USER_ID, [
            $this->answer(31, 'Du trinkst gern Kaffee [Memory:'.self::STORED.'].', self::AFTER),
            $this->answer(32, 'Du trinkst gern Tee [Memory:'.self::STORED.'].', self::AFTER),
            $this->answer(33, 'Du trinkst gern Tee [Memory:'.self::STORED.'].', self::CHANGED),
        ]);

        self::assertSame([31 => true], $gone);
    }

    /**
     * A model cuts a long id short. Two memories made in the same second
     * start alike, so a cut id does not say which one it meant: it proves
     * no memory, and the answer is not quoted.
     */
    public function testAShortenedIdProvesNoMemory(): void
    {
        $quotes = $this->quotes();

        self::assertSame([31 => true], $quotes->among(self::USER_ID, [$this->answer(31, 'Tee [Memory:17966495623...].')]));
        self::assertSame([31 => true], $quotes->among(self::USER_ID, [$this->answer(31, 'Tee [Memory:1796...].')]));
        self::assertSame([], $quotes->among(self::USER_ID, [$this->answer(31, 'Tee [Memory:0'.self::STORED.'].')]));
        self::assertSame([31 => true], $quotes->among(self::USER_ID, [$this->answer(31, 'Tee [Memory:99999999999999999999999999].')]));
    }

    /**
     * What the model wrote in its scratchpad was never shown: a deleted
     * memory it only thought about does not take the answer away.
     */
    public function testACitationInTheScratchpadOfAnAnswerDoesNotCount(): void
    {
        $answer = $this->answer(31, '<think>Früher: Teal [Memory:'.self::DELETED.'].</think>Du trinkst gern Tee [Memory:'.self::STORED.'].');
        $said = $this->answer(32, '<think>Tee.</think>Deine Lieblingsfarbe ist Teal [Memory:'.self::DELETED.'].');
        $typed = $this->answer(33, 'Ich schrieb <think>Teal [Memory:'.self::DELETED.']</think> in mein Dokument.');
        $typed->setDirection('IN');

        self::assertSame([32 => true, 33 => true], $this->quotes()->among(self::USER_ID, [$answer, $said, $typed]));
    }

    /**
     * A reply notes the memories its turn had in the prompt. It may state
     * one without citing it, so once one of them is deleted it is not
     * quoted. A change does not take it away: whether the reply states that
     * memory at all is not known. A note without times reads the same way.
     */
    public function testAReplyWhoseTurnHadADeletedMemoryInThePromptIsFound(): void
    {
        $gone = $this->quotes([
            31 => self::STORED.':'.self::CHANGED.','.self::DELETED.':'.self::BEFORE,
            32 => self::STORED.':'.self::BEFORE,
            33 => self::STORED.','.self::DELETED,
        ])->among(self::USER_ID, [
            $this->answer(31, 'Deine Lieblingsfarbe ist Teal.'),
            $this->answer(32, 'Du trinkst gern Kaffee.', self::BEFORE),
            $this->answer(33, 'Deine Lieblingsfarbe ist Teal.'),
        ]);

        self::assertSame([31 => true, 33 => true], $gone);
    }

    /** The notes of all messages come in one query, not one per message. */
    public function testTheNotesOfAllMessagesAreReadAtOnce(): void
    {
        $messages = $this->createMock(OtherChatTailRepository::class);
        $messages->expects(self::once())->method('findMemoriesLoadedNotes')->with([31, 32, 33])->willReturn([]);
        $quotes = new GoneMemoryQuotes($this->memories(), $messages, new NullLogger());

        $quotes->among(self::USER_ID, [$this->answer(31, 'a'), $this->answer(32, 'b'), $this->answer(33, 'c [Memory:'.self::STORED.']')]);
    }

    public function testTextsWithoutACitationNeedNoLookup(): void
    {
        $memories = $this->createMock(UserMemoryRepository::class);
        $memories->expects(self::never())->method('findActiveChangeTimes');
        $quotes = new GoneMemoryQuotes($memories, $this->createStub(OtherChatTailRepository::class), new NullLogger());

        self::assertSame([], $quotes->among(self::USER_ID, [$this->answer(31, 'Du wohnst in Köln.'), $this->answer(32, 'Siehe [Message:5].')]));
        self::assertSame([], $quotes->among(self::USER_ID, []));
    }

    public function testTheMessagesOfADigestSearchAreReadForTheirCitations(): void
    {
        $messages = $this->createMock(OtherChatTailRepository::class);
        $messages->expects(self::once())
            ->method('findWrittenFromMemories')
            ->with(self::USER_ID, [31, 32, 33])
            ->willReturn([
                $this->answer(31, 'Deine Lieblingsfarbe ist Teal [Memory:'.self::DELETED.'].'),
                $this->answer(32, 'Du trinkst gern Tee [Memory:'.self::STORED.'].'),
            ]);

        $gone = (new GoneMemoryQuotes($this->memories(), $messages, new NullLogger()))->amongMessages(self::USER_ID, [31, 32, 33]);

        self::assertSame([31 => true], $gone);
    }

    /**
     * A failed lookup must not cost the turn: the messages are quoted as
     * they were before this check existed.
     */
    public function testAFailedLookupKeepsEveryQuote(): void
    {
        $memories = $this->createStub(UserMemoryRepository::class);
        $memories->method('findActiveChangeTimes')->willThrowException(new \RuntimeException('db down'));
        $messages = $this->createStub(OtherChatTailRepository::class);
        $messages->method('findWrittenFromMemories')->willThrowException(new \RuntimeException('db down'));
        $quotes = new GoneMemoryQuotes($memories, $messages, new NullLogger());

        self::assertSame([], $quotes->among(self::USER_ID, [$this->answer(31, 'Teal [Memory:'.self::DELETED.'].')]));
        self::assertSame([], $quotes->amongMessages(self::USER_ID, [31]));

        $notes = $this->createStub(OtherChatTailRepository::class);
        $notes->method('findMemoriesLoadedNotes')->willThrowException(new \RuntimeException('db down'));
        $quotes = new GoneMemoryQuotes($this->memories(), $notes, new NullLogger());

        self::assertSame([], $quotes->among(self::USER_ID, [$this->answer(31, 'Teal [Memory:'.self::DELETED.'].')]));
    }

    /**
     * @param array<int, string> $notes message id → what the reply notes about the memories of its turn
     */
    private function quotes(array $notes = []): GoneMemoryQuotes
    {
        $messages = $this->createStub(OtherChatTailRepository::class);
        $messages->method('findMemoriesLoadedNotes')->willReturn($notes);

        return new GoneMemoryQuotes($this->memories(), $messages, new NullLogger());
    }

    private function memories(): UserMemoryRepository
    {
        $memories = $this->createStub(UserMemoryRepository::class);
        $memories->method('findActiveChangeTimes')->willReturn([self::STORED => self::CHANGED]);

        return $memories;
    }

    private function answer(int $id, string $text, int $written = self::AFTER): Message
    {
        $message = new Message();
        $message->setText($text);
        $message->setDirection('OUT');
        $message->setProviderIndex('openrouter');
        $message->setUnixTimestamp($written);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, $id);

        return $message;
    }
}
