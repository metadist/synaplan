<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Email\Turn;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Service\Auth\AccountActivityRecorder;
use App\Service\Email\Turn\EmailConversation;
use App\Service\Email\Turn\EmailInjectionReply;
use App\Service\Email\Turn\EmailReply;
use App\Service\Email\Turn\EmailThread;
use App\Service\Email\Turn\EmailTurn;
use App\Service\Email\Turn\InboundEmail;
use App\Service\Email\Turn\StoredInboundEmail;
use PHPUnit\Framework\TestCase;

final class EmailTurnTest extends TestCase
{
    public function testAnAcceptedMailIsTheSendersEmailActivity(): void
    {
        $email = new InboundEmail(
            'ada@example.com',
            'smart@synaplan.test',
            'Hello',
            'What is on my calendar?',
            new EmailThread('<msg-1@example.com>', null, null),
            null,
            'fp',
            [],
            $this->createStub(User::class),
            false,
        );
        $conversation = $this->createStub(EmailConversation::class);
        $conversation->method('store')->willReturn(new StoredInboundEmail(new Chat(), new Message()));
        $reply = $this->createStub(EmailReply::class);
        $reply->method('answer')->willReturn(['success' => true]);
        $activity = $this->createMock(AccountActivityRecorder::class);
        $activity->expects(self::once())->method('record')->with(self::identicalTo($email->user), AccountActivityChannel::Email);

        $answer = (new EmailTurn($conversation, $this->createStub(EmailInjectionReply::class), $reply, $activity))->answer($email);

        self::assertSame(['success' => true], $answer);
    }
}
