<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message;

use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\MessageRepository;
use App\Repository\SearchResultRepository;
use App\Service\Auth\ProviderDiagnosticsAccess;
use App\Service\File\DataUrlFixer;
use App\Service\Message\MessageApiFormatter;
use App\Service\Project\File\ProjectChatFullNotice;
use PHPUnit\Framework\TestCase;

/**
 * The message whose file found its project full says so in the history and
 * in the single-message row; every other message stays silent.
 */
final class MessageApiFormatterProjectFullTest extends TestCase
{
    private MessageApiFormatter $formatter;

    protected function setUp(): void
    {
        $this->formatter = new MessageApiFormatter(
            $this->createMock(MessageRepository::class),
            $this->createMock(SearchResultRepository::class),
            $this->createMock(DataUrlFixer::class),
            $this->createStub(ProviderDiagnosticsAccess::class),
        );
    }

    public function testTheMarkedMessageOfThePersonSaysTheProjectIsFull(): void
    {
        $message = $this->message('IN');
        $message->setMeta(MessageMeta::KEY_PROJECT_FULL, ProjectChatFullNotice::SAID);

        self::assertTrue($this->formatter->format($message)['projectFull']);
    }

    public function testTheMarkedAnswerSaysItForAFileTheAiMade(): void
    {
        $message = $this->message('OUT');
        $message->setMeta(MessageMeta::KEY_PROJECT_FULL, ProjectChatFullNotice::SAID);

        self::assertTrue($this->formatter->format($message)['projectFull']);
    }

    public function testAMessageWithoutTheMarkStaysSilent(): void
    {
        self::assertFalse($this->formatter->format($this->message('IN'))['projectFull']);
    }

    public function testOnlyTheServersOwnValueCounts(): void
    {
        $message = $this->message('IN');
        $message->setMeta(MessageMeta::KEY_PROJECT_FULL, '0');

        self::assertFalse($this->formatter->format($message)['projectFull']);
    }

    public function testTheVoiceNoteNextToItKeepsItsShape(): void
    {
        $message = $this->message('OUT');
        $message->setMeta('voice_reply_failed', 'provider_error');

        $row = $this->formatter->format($message);

        self::assertSame('provider_error', $row['voiceReplyFailed']);
        self::assertFalse($row['projectFull']);
    }

    public function testAPubliclySharedChatDoesNotTellItsReader(): void
    {
        $message = $this->message('IN');
        $message->setMeta(MessageMeta::KEY_PROJECT_FULL, ProjectChatFullNotice::SAID);

        $rows = $this->formatter->formatManyForPublicShare([$message]);

        self::assertCount(1, $rows);
        self::assertFalse($rows[0]['projectFull']);
        self::assertSame('Here is the contract.', $rows[0]['text']);
    }

    private function message(string $direction): Message
    {
        $message = new Message();
        $message->setDirection($direction);
        $message->setText('Here is the contract.');
        $message->setUnixTimestamp(1_720_000_000);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, 4242);

        return $message;
    }
}
