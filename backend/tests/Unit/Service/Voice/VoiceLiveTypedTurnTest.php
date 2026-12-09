<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Voice;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Repository\ChatRepository;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Service\Voice\VoiceLiveAttachments;
use App\Service\Voice\VoiceLiveQuestion;
use App\Service\Voice\VoiceLiveTypedTurn;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class VoiceLiveTypedTurnTest extends TestCase
{
    private const USER = 4;
    private const CHAT = 9;

    public function testAQuoteFromTheCallersOwnChatKeepsItsSource(): void
    {
        $messages = $this->createMock(MessageRepository::class);
        $messages->expects($this->once())->method('find')->with(41)->willReturn($this->row(self::USER, self::CHAT));
        $messages->expects($this->once())->method('flush');
        $message = $this->stored();

        $options = $this->turn($messages)->prepare($message, $this->session(), $this->user(), $this->typed([
            'quote' => ['text' => 'the passage', 'messageId' => 41],
        ]));

        self::assertSame(['quoted_text' => 'the passage', 'quoted_message_id' => 41], $options);
        self::assertSame('the passage', $message->getMeta('quoted_text'));
        self::assertSame('41', $message->getMeta('quoted_message_id'));
    }

    public function testAQuotedMessageOfSomeoneElseOrAnotherChatIsOnlyText(): void
    {
        foreach ([$this->row(5, self::CHAT), $this->row(self::USER, 10), null] as $source) {
            $messages = $this->createStub(MessageRepository::class);
            $messages->method('find')->willReturn($source);
            $message = $this->stored();

            $options = $this->turn($messages)->prepare($message, $this->session(), $this->user(), $this->typed([
                'quote' => ['text' => 'the passage', 'messageId' => 41],
            ]));

            self::assertSame(['quoted_text' => 'the passage'], $options);
            self::assertNull($message->getMeta('quoted_message_id'));
        }
    }

    public function testThePickedFolderIsSearchedUnlessTheChatBelongsToAProject(): void
    {
        $question = $this->typed(['folder' => 'Contracts']);

        $plain = $this->createStub(ChatRepository::class);
        $plain->method('find')->willReturn(new Chat());
        self::assertSame(
            ['rag_group_key' => 'Contracts'],
            $this->turn(null, $plain)->prepare($this->stored(), $this->session(), $this->user(), $question),
        );

        $project = $this->createStub(ChatRepository::class);
        $project->method('find')->willReturn((new Chat())->setProjectId(3));
        self::assertSame([], $this->turn(null, $project)->prepare($this->stored(), $this->session(), $this->user(), $question));
    }

    public function testAnIncognitoCallKeepsTheQuoteInMemory(): void
    {
        $messages = $this->createMock(MessageRepository::class);
        $messages->expects($this->never())->method('flush');

        $options = $this->turn($messages)->prepare(new Message(), $this->session(), $this->user(), $this->typed([
            'quote' => ['text' => 'the passage'],
        ]));

        self::assertSame(['quoted_text' => 'the passage'], $options);
    }

    public function testASpokenQuestionBringsNothingAlong(): void
    {
        $files = $this->createMock(FileRepository::class);
        $files->expects($this->never())->method('findByUserAndIds');
        $turn = new VoiceLiveTypedTurn(new VoiceLiveAttachments($files, new NullLogger()));

        self::assertSame([], $turn->prepare($this->stored(), $this->session(), $this->user(), VoiceLiveQuestion::spoken('Hello')));
    }

    private function turn(?MessageRepository $messages, ?ChatRepository $chats = null): VoiceLiveTypedTurn
    {
        return new VoiceLiveTypedTurn(
            new VoiceLiveAttachments($this->createStub(FileRepository::class), new NullLogger()),
            $messages,
            $chats,
        );
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function typed(array $extra): VoiceLiveQuestion
    {
        return VoiceLiveQuestion::fromBody(['question' => 'What does this mean?', 'typed' => true] + $extra);
    }

    private function session(): VoiceSession
    {
        return (new VoiceSession())->setUserId(self::USER)->setChatId(self::CHAT)->setStatus('live');
    }

    private function user(): User
    {
        $user = (new User())->setMail('voice@synaplan.internal');
        (new \ReflectionProperty($user, 'id'))->setValue($user, self::USER);

        return $user;
    }

    private function stored(): Message
    {
        $message = new Message();
        (new \ReflectionProperty($message, 'id'))->setValue($message, 77);

        return $message;
    }

    private function row(int $userId, int $chatId): Message
    {
        return (new Message())->setUserId($userId)->setChatId($chatId);
    }
}
