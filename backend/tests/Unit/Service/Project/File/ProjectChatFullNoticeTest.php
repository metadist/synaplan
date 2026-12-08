<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\MessageMetaRepository;
use App\Service\Project\File\ProjectChatFullNotice;
use App\Service\Realtime\SseWriter;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * "The project is full" is said once per chat, and the open chat hears it in
 * the turn that found no room, not only after a reload.
 */
final class ProjectChatFullNoticeTest extends TestCase
{
    public function testTheFirstMessageOfAChatCarriesTheMark(): void
    {
        $metas = $this->createMock(MessageMetaRepository::class);
        $metas->method('findMessageInChatByMeta')->willReturn(null);
        $message = $this->message();

        self::assertTrue($this->notice($metas)->once($this->chat(), $message));
        self::assertTrue(ProjectChatFullNotice::saidOn($message));
    }

    public function testALaterMessageOfTheSameChatStaysSilent(): void
    {
        $metas = $this->createMock(MessageMetaRepository::class);
        $metas->method('findMessageInChatByMeta')->willReturn($this->message(7));
        $message = $this->message();

        self::assertFalse($this->notice($metas)->once($this->chat(), $message));
        self::assertFalse(ProjectChatFullNotice::saidOn($message));
    }

    public function testNoMessageSaysNothing(): void
    {
        self::assertFalse(ProjectChatFullNotice::saidOn(null));
    }

    public function testTheOpenChatHearsItInTheSameTurn(): void
    {
        $message = $this->message();
        $message->setMeta(MessageMeta::KEY_PROJECT_FULL, ProjectChatFullNotice::SAID);

        $frames = $this->framesOf(static fn (SseWriter $sse) => ProjectChatFullNotice::announce($sse, $message));

        self::assertSame([['status' => ProjectChatFullNotice::EVENT]], $frames);
    }

    public function testAnUnmarkedMessageSendsNothing(): void
    {
        $message = $this->message();

        self::assertSame([], $this->framesOf(static fn (SseWriter $sse) => ProjectChatFullNotice::announce($sse, $message)));
    }

    public function testTheMarkOfAHiddenContinuationRequestMovesToItsAnswer(): void
    {
        $hidden = $this->message(50);
        $hidden->setMeta(MessageMeta::KEY_PROJECT_FULL, ProjectChatFullNotice::SAID);
        $answer = $this->message(49);

        self::assertTrue(ProjectChatFullNotice::handOver($hidden, $answer));
        self::assertFalse(ProjectChatFullNotice::saidOn($hidden));
        self::assertTrue(ProjectChatFullNotice::saidOn($answer));
    }

    public function testAnUnmarkedRequestHandsNothingOver(): void
    {
        $answer = $this->message(49);

        self::assertFalse(ProjectChatFullNotice::handOver($this->message(50), $answer));
        self::assertFalse(ProjectChatFullNotice::handOver(null, $answer));
        self::assertFalse(ProjectChatFullNotice::saidOn($answer));
    }

    private function notice(MessageMetaRepository $metas): ProjectChatFullNotice
    {
        return new ProjectChatFullNotice($metas, $this->createStub(EntityManagerInterface::class));
    }

    private function chat(): Chat
    {
        $chat = new Chat();
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, 31);

        return $chat;
    }

    private function message(int $id = 4242): Message
    {
        $message = new Message();
        $message->setDirection('IN');
        $message->setText('Here is the contract.');
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, $id);

        return $message;
    }

    /**
     * @param callable(SseWriter): void $send
     *
     * @return list<array<string, mixed>>
     */
    private function framesOf(callable $send): array
    {
        ob_start();
        try {
            $send(new SseWriter(true));
        } finally {
            $raw = (string) ob_get_clean();
        }

        $frames = [];
        foreach (preg_split("/\n\n+/", trim($raw)) ?: [] as $frame) {
            if (str_starts_with($frame, 'data: ')) {
                $frames[] = json_decode(substr($frame, 6), true);
            }
        }

        return $frames;
    }
}
