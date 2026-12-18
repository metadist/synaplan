<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message;

use App\Entity\Message;
use App\Service\Message\MessageApiFormatter;
use PHPUnit\Framework\TestCase;

/**
 * "Continue response" stores a hidden request only to carry the turn's
 * tracking id. A reload must not show it as a question of the person, also
 * for rows stored before it kept its hidden status.
 */
final class MessageApiFormatterContinuationTest extends TestCase
{
    public function testTheHiddenContinuationRequestIsNotShown(): void
    {
        $question = $this->message('IN', 'CHAT', 'complete');
        $answer = $this->message('OUT', 'general', 'complete');
        $hidden = $this->message('IN', Message::CONTINUE_TOPIC, 'hidden');
        $older = $this->message('IN', Message::CONTINUE_TOPIC, 'complete');

        self::assertSame([$question, $answer], MessageApiFormatter::visible([$question, $answer, $hidden, $older]));
    }

    public function testOnlyTheRequestCountsAsTheContinuation(): void
    {
        self::assertTrue($this->message('IN', Message::CONTINUE_TOPIC, 'hidden')->isContinuationRequest());
        self::assertFalse($this->message('OUT', Message::CONTINUE_TOPIC, 'complete')->isContinuationRequest());
        self::assertFalse($this->message('IN', 'CHAT', 'complete')->isContinuationRequest());
    }

    private function message(string $direction, string $topic, string $status): Message
    {
        return (new Message())->setDirection($direction)->setTopic($topic)->setStatus($status)->setText('Text');
    }
}
