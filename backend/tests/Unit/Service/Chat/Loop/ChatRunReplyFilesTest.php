<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatRunReplyFiles;
use App\Service\Chat\Loop\ChatRunState;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * What a run makes stands under its own answer. In a chat several people
 * write in, the rows lie in the account of the owner, and the run of one of
 * them never touches the answer or the message of another.
 */
final class ChatRunReplyFilesTest extends TestCase
{
    private const PERSON = 8;
    private const OWNER = 7;
    private const CHAT_ID = 11;
    private const ASKED = 5;
    private const ANSWERED = 6;

    /**
     * @return iterable<string, array{0: int, 1: int|null, 2: bool}>
     */
    public static function rowsOfTheTurn(): iterable
    {
        yield 'a chat of their own' => [self::PERSON, null, true];
        yield 'the chat of somebody else' => [self::OWNER, self::PERSON, true];
        yield 'the turn of the owner of that chat' => [self::OWNER, null, false];
        yield 'the turn of a third person in it' => [self::OWNER, 9, false];
        yield 'a turn of a third person in their own chat' => [self::PERSON, 9, false];
    }

    #[DataProvider('rowsOfTheTurn')]
    public function testFilesShowUnderTheTurnOfThePersonOnly(int $account, ?int $author, bool $theirs): void
    {
        $asked = $this->row(self::ASKED, 'IN', $account, $author);
        $answered = $this->row(self::ANSWERED, 'OUT', $account, $author);
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturnMap([[self::ASKED, null, null, $asked], [self::ANSWERED, null, null, $answered]]);
        $files = new ChatRunReplyFiles(
            $messages,
            $this->createStub(EntityManagerInterface::class),
            new IncognitoSessions(new MemoryRunKeys(new MockClock())),
            new MockClock(),
        );
        $state = new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::PERSON, self::CHAT_ID, self::ASKED, 'openai', 'gpt-5.4', 'en', 'Base.', [], 1_000);
        $state->replyMessageId = self::ANSWERED;
        [$made, $fetched] = [new File(), new File()];

        self::assertSame($theirs ? $asked : null, $files->incoming($state));
        self::assertSame([$theirs, $theirs], [$files->attach($state, $made), $files->attachToIncoming($state, $fetched)]);
        self::assertSame(
            $theirs ? [[$fetched], [$made]] : [[], []],
            [$asked->getFiles()->toArray(), $answered->getFiles()->toArray()],
        );
    }

    private function row(int $id, string $direction, int $account, ?int $author): Message
    {
        $message = (new Message())->setUserId($account)->setAuthorId($author)->setChatId(self::CHAT_ID)->setDirection($direction);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, $id);

        return $message;
    }
}
