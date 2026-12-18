<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Message;
use PHPUnit\Framework\TestCase;

final class MessageHiddenStatusTest extends TestCase
{
    public function testAHiddenMessageStaysHiddenWhenItsTurnSettles(): void
    {
        foreach (['complete', 'cancelled', 'error'] as $settled) {
            $message = (new Message())->setStatus(Message::STATUS_HIDDEN);
            $message->setStatus($settled);

            self::assertTrue($message->isHidden(), $settled);
            self::assertSame(Message::STATUS_HIDDEN, $message->getStatus());
        }
    }

    public function testAVisibleMessageTakesEveryStatus(): void
    {
        $message = (new Message())->setStatus('processing');
        $message->setStatus('complete');

        self::assertFalse($message->isHidden());
        self::assertSame('complete', $message->getStatus());
    }
}
