<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Run;

use App\Entity\Message;
use App\Service\Chat\Run\RunningReply;
use PHPUnit\Framework\TestCase;

final class RunningReplyTest extends TestCase
{
    public function testTheRunningTurnsStoredAnswerIsLeftOut(): void
    {
        $earlier = $this->message(10);
        $question = $this->message(11);
        $answer = $this->message(12);

        $kept = RunningReply::leaveOut([$earlier, $question, $answer], ['replyMessageId' => 12]);

        self::assertSame([$earlier, $question], $kept);
    }

    public function testWithoutARunningTurnTheHistoryStaysWhole(): void
    {
        $answer = $this->message(12);

        self::assertSame([$answer], RunningReply::leaveOut([$answer], null));
        self::assertSame([$answer], RunningReply::leaveOut([$answer], ['replyMessageId' => null]));
    }

    private function message(int $id): Message
    {
        $message = new Message();
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, $id);

        return $message;
    }
}
