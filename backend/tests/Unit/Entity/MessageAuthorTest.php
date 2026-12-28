<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Message;
use PHPUnit\Framework\TestCase;

/**
 * A message has two accounts: the one its chat lies under, and the person
 * who wrote it. They differ once somebody else writes into a chat. A turn
 * runs for the person.
 */
final class MessageAuthorTest extends TestCase
{
    private const OWNER = 7;
    private const MEMBER = 9;

    public function testWithoutAStoredAuthorTheAccountOfTheChatWroteIt(): void
    {
        $message = $this->message('IN');

        self::assertSame(self::OWNER, $message->authorId());
        self::assertSame(self::OWNER, Message::personOf($message));
    }

    public function testAMessageOfSomebodyElseStaysInTheChatsAccountAndRunsForItsAuthor(): void
    {
        $message = $this->message('IN')->setAuthorId(self::MEMBER);

        self::assertSame(self::OWNER, $message->getUserId());
        self::assertSame(self::MEMBER, $message->authorId());
        self::assertSame(self::MEMBER, Message::personOf($message));
    }

    public function testAnAnswerWasWrittenByNobody(): void
    {
        $answer = $this->message('OUT');

        self::assertNull($answer->authorId());
        self::assertSame(self::OWNER, Message::personOf($answer));
    }

    public function testAWorkingCopyForAStepRunsForTheSamePerson(): void
    {
        $step = (new Message())->forTurnOf($this->message('IN')->setAuthorId(self::MEMBER));

        self::assertSame(self::OWNER, $step->getUserId());
        self::assertSame(self::MEMBER, Message::personOf($step));
    }

    private function message(string $direction): Message
    {
        return (new Message())->setUserId(self::OWNER)->setDirection($direction);
    }
}
