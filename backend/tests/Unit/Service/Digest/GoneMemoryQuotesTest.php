<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Digest;

use App\Repository\OtherChatTailRepository;
use App\Repository\UserMemoryRepository;
use App\Service\Digest\GoneMemoryQuotes;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * #3527: an answer that was written from a memory the account deleted
 * since must not be quoted into another chat. It states a value nothing
 * corrects any more.
 */
final class GoneMemoryQuotesTest extends TestCase
{
    private const USER_ID = 7;
    private const STORED = 1796649562357527;
    private const DELETED = 1796649500000001;

    public function testAMessageThatCitesADeletedMemoryIsFound(): void
    {
        $gone = $this->quotes([self::STORED])->among(self::USER_ID, [
            31 => 'Deine Lieblingsfarbe ist Teal [Memory:'.self::DELETED.'].',
            32 => 'Du trinkst gern Tee [Memory:'.self::STORED.'].',
            33 => 'Du wohnst in Köln.',
        ]);

        self::assertSame([31 => true], $gone);
    }

    public function testOneDeletedMemoryAmongSeveralIsEnough(): void
    {
        $gone = $this->quotes([self::STORED])->among(self::USER_ID, [
            31 => 'Tee [Memory:'.self::STORED.'] und Teal [Memory: '.self::DELETED.'].',
        ]);

        self::assertSame([31 => true], $gone);
    }

    /**
     * A model cuts a long id short. From ten digits on the start of a
     * stored id counts as that memory, as it does for the badge.
     */
    public function testAShortenedIdOfAStoredMemoryCountsAsStored(): void
    {
        $quotes = $this->quotes([self::STORED]);

        self::assertSame([], $quotes->among(self::USER_ID, [31 => 'Tee [Memory:17966495623...].']));
        self::assertSame([], $quotes->among(self::USER_ID, [31 => 'Tee [Memory:0'.self::STORED.'].']));
        self::assertSame([31 => true], $quotes->among(self::USER_ID, [31 => 'Tee [Memory:1796...].']));
        self::assertSame([31 => true], $quotes->among(self::USER_ID, [31 => 'Tee [Memory:17966495009].']));
    }

    public function testTextsWithoutACitationNeedNoLookup(): void
    {
        $memories = $this->createMock(UserMemoryRepository::class);
        $memories->expects(self::never())->method('findActiveIds');
        $quotes = new GoneMemoryQuotes($memories, $this->createStub(OtherChatTailRepository::class), new NullLogger());

        self::assertSame([], $quotes->among(self::USER_ID, [31 => 'Du wohnst in Köln.', 32 => 'Siehe [Message:5].']));
        self::assertSame([], $quotes->among(self::USER_ID, []));
    }

    public function testTheMessagesOfADigestSearchAreReadForTheirCitations(): void
    {
        $messages = $this->createMock(OtherChatTailRepository::class);
        $messages->expects(self::once())
            ->method('findTextsCitingAMemory')
            ->with(self::USER_ID, [31, 32, 33])
            ->willReturn([
                31 => 'Deine Lieblingsfarbe ist Teal [Memory:'.self::DELETED.'].',
                32 => 'Du trinkst gern Tee [Memory:'.self::STORED.'].',
            ]);
        $memories = $this->createStub(UserMemoryRepository::class);
        $memories->method('findActiveIds')->willReturn([self::STORED]);

        $gone = (new GoneMemoryQuotes($memories, $messages, new NullLogger()))->amongMessages(self::USER_ID, [31, 32, 33]);

        self::assertSame([31 => true], $gone);
    }

    /**
     * A failed lookup must not cost the turn: the messages are quoted as
     * they were before this check existed.
     */
    public function testAFailedLookupKeepsEveryQuote(): void
    {
        $memories = $this->createStub(UserMemoryRepository::class);
        $memories->method('findActiveIds')->willThrowException(new \RuntimeException('db down'));
        $messages = $this->createStub(OtherChatTailRepository::class);
        $messages->method('findTextsCitingAMemory')->willThrowException(new \RuntimeException('db down'));
        $quotes = new GoneMemoryQuotes($memories, $messages, new NullLogger());

        self::assertSame([], $quotes->among(self::USER_ID, [31 => 'Teal [Memory:'.self::DELETED.'].']));
        self::assertSame([], $quotes->amongMessages(self::USER_ID, [31]));
    }

    /**
     * @param list<int> $storedIds
     */
    private function quotes(array $storedIds): GoneMemoryQuotes
    {
        $memories = $this->createStub(UserMemoryRepository::class);
        $memories->method('findActiveIds')->willReturn($storedIds);

        return new GoneMemoryQuotes($memories, $this->createStub(OtherChatTailRepository::class), new NullLogger());
    }
}
