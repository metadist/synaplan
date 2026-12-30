<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\FileRepository;
use App\Repository\UserMemoryRepository;
use App\Service\Chat\Loop\ChatLoopTurn;
use App\Service\Chat\Stream\ContinuationSeam;
use App\Service\Chat\Stream\ReplyMemoryCitations;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamChunkRelay;
use App\Service\Chat\Stream\StreamGeneratedFiles;
use App\Service\Chat\Stream\StreamMessageMeta;
use App\Service\Chat\Stream\StreamReply;
use App\Service\Chat\Stream\StreamReplyPersister;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamTurnState;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Media\MediaCancellationStore;
use App\Service\Media\MediaJobRebinder;
use App\Service\Memory\MemoryCitationFilter;
use App\Service\Project\ProjectMemoryWall;
use App\Service\Realtime\SseWriter;
use App\Service\Usage\TurnUsageRows;
use App\Tests\Support\ChatOfOnePerson;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The stored text of a streamed reply never shows a raw document envelope.
 *
 * A prose-wrapped or malformed {"BFILEPATH", …} envelope that cannot become
 * a file is stored as the failure marker the client translates (#1406), and
 * goes out live when the client received no data chunk yet. A document the
 * tool loop already wrote wins over the marker.
 */
#[AllowMockObjectsWithoutExpectations]
final class StreamReplyPersisterTest extends TestCase
{
    private const MALFORMED_ENVELOPE = 'Here is your file: {"BFILEPATH":"slides.pptx","BFILETEXT":"unterminated';

    private LoggerInterface&MockObject $logger;
    private EntityManagerInterface&MockObject $em;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
    }

    public function testMalformedOfficemakerEnvelopeIsReplacedWithFailureMarker(): void
    {
        $this->logger
            ->expects(self::once())
            ->method('warning')
            ->with(
                'StreamController: officemaker reply carried an unparseable file envelope; suppressing raw blob',
                ['text_length' => strlen(self::MALFORMED_ENVELOPE)],
            );

        [$reply, $frames] = $this->persist(self::MALFORMED_ENVELOPE, 'officemaker');

        self::assertSame('__FILE_GENERATION_FAILED__', $reply->text);
        self::assertSame('__FILE_GENERATION_FAILED__', $reply->outgoing->getText());
        self::assertContains(['status' => 'data', 'chunk' => '__FILE_GENERATION_FAILED__'], $frames, 'the marker must reach a client that saw no data chunk');
    }

    public function testRegularTextAndOtherTopicsRemainUntouched(): void
    {
        $this->logger->expects(self::never())->method('warning');

        self::assertSame('Regular reply', $this->persist('Regular reply', 'officemaker')[0]->text);
        self::assertSame(self::MALFORMED_ENVELOPE, $this->persist(self::MALFORMED_ENVELOPE, 'chat')[0]->text);
    }

    public function testADocumentTheToolLoopWroteWinsOverTheFailureMarker(): void
    {
        $file = new File();
        $file->setUserId(7);
        $file->setFileName('slides.pptx');
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($file);
        $this->em->method('getRepository')->willReturn($files);

        [$reply] = $this->persist(self::MALFORMED_ENVELOPE, 'officemaker', ['generated_file' => ['id' => 5]]);

        self::assertSame('__FILE_GENERATED__:slides.pptx', $reply->text);
        self::assertSame($file, $reply->generatedFile);
    }

    public function testADocumentTheToolLoopWroteKeepsTheChangeNote(): void
    {
        $file = new File();
        $file->setUserId(7);
        $file->setFileName('slides.pptx');
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($file);
        $this->em->method('getRepository')->willReturn($files);

        [$reply] = $this->persist(
            'I replaced the timeline with three columns.',
            'officemaker',
            ['generated_file' => ['id' => 5]],
        );

        self::assertSame(
            "__FILE_GENERATED__:slides.pptx\n\nI replaced the timeline with three columns.",
            $reply->text,
        );
    }

    public function testAHandedOverTurnKeepsTheMessageTheRunAnswersIn(): void
    {
        $chat = $this->chat();
        $row = $this->reply($chat->getId(), 7);
        $this->em->expects(self::atLeastOnce())->method('find')->with(Message::class, 31)->willReturn($row);
        $this->em->expects(self::never())->method('persist');

        [$reply] = $this->persist('Let me look.', 'chat', [ChatLoopTurn::REPLY_ID => 31], $chat);

        self::assertSame($row, $reply->outgoing);
        self::assertSame('Running', $row->getText(), 'the run writes the answer, not the stream');
    }

    public function testAMessageOfAnotherChatOrPersonIsNotTakenOver(): void
    {
        $chat = $this->chat();
        foreach ([$this->reply(99, 7), $this->reply($chat->getId(), 8)] as $foreign) {
            $this->em = $this->createMock(EntityManagerInterface::class);
            $this->em->method('find')->willReturn($foreign);

            [$reply] = $this->persist('Answer', 'chat', [ChatLoopTurn::REPLY_ID => 31], $chat);

            self::assertNotSame($foreign, $reply->outgoing);
            self::assertSame('Running', $foreign->getText());
        }
    }

    /** A question lies in the account of its chat, whoever wrote it. So does its answer. */
    public function testTheAnswerToSomebodyElseLiesInTheAccountOfTheChat(): void
    {
        $chat = $this->chat()->setUserId(5);
        $row = $this->reply($chat->getId(), 5);
        $this->em->method('find')->willReturn($row);
        $question = (new Message())->setUserId(5)->setAuthorId(7)->setDirection('IN')->setProviderIndex('WEB')->setText('Make me slides');

        [$answer] = $this->persist('Answer', 'chat', chat: $chat, question: $question);
        [$handedOver] = $this->persist('Let me look.', 'chat', [ChatLoopTurn::REPLY_ID => 31], $chat, question: $question);

        self::assertSame(5, $answer->outgoing->getUserId());
        self::assertNull($answer->outgoing->authorId());
        self::assertSame($row, $handedOver->outgoing);
    }

    /** The person left the project while the run answered: the chat and the row are the owner's by now. */
    public function testAHandedOverTurnFindsItsMessageInTheAccountTheChatPassedTo(): void
    {
        $chat = $this->chat()->setUserId(5);
        $theirs = $this->reply($chat->getId(), 5)->setAuthorId(7);
        $ofSomebodyElse = $this->reply($chat->getId(), 5)->setAuthorId(8);
        $question = (new Message())->setUserId(7)->setAuthorId(7)->setDirection('IN')->setProviderIndex('WEB')->setText('Make me slides');
        $this->em->method('find')->willReturnOnConsecutiveCalls($theirs, $ofSomebodyElse);

        [$found] = $this->persist('Let me look.', 'chat', [ChatLoopTurn::REPLY_ID => 31], $chat, question: $question);
        [$other] = $this->persist('Let me look.', 'chat', [ChatLoopTurn::REPLY_ID => 31], $chat, question: $question);

        self::assertSame($theirs, $found->outgoing);
        self::assertNotSame($ofSomebodyElse, $other->outgoing);
    }

    public function testAContinuationAppendsToItsAnswerAndKeepsItsRequestHidden(): void
    {
        $answer = (new Message())->setUserId(7)->setDirection('OUT')->setText('First half, ')->setStatus('complete');

        [$reply, , $incoming] = $this->persist('second half.', 'general', continued: $answer);

        self::assertSame($answer, $reply->outgoing);
        self::assertSame('First half, second half.', $answer->getText());
        self::assertSame('hidden', $incoming->getStatus());
        self::assertTrue($incoming->isContinuationRequest());
    }

    /** The rest is written with what others wrote in the chat by now. */
    public function testAnAnswerFromBeforeTheChatWasSharedStaysOutOfMemoryOnceItGoesOn(): void
    {
        $before = (new Message())->setUserId(7)->setChatId(3)->setDirection('OUT')->setText('First half, ')->setStatus('complete');
        $alone = (new Message())->setUserId(7)->setDirection('OUT')->setText('First half, ')->setStatus('complete');

        $this->persist('second half.', 'general', continued: $before, shared: true);
        $this->persist('second half.', 'general', continued: $alone);

        self::assertSame(['First half, second half.', '0'], [$before->getText(), $before->getMeta(MessageMeta::KEY_PROJECT)]);
        self::assertNull($alone->getMeta(MessageMeta::KEY_PROJECT));
    }

    public function testAContinuationKeepsTheUsageOfThePartItContinues(): void
    {
        $answer = (new Message())->setUserId(7)->setDirection('OUT')->setText('First half, ')->setStatus('complete');
        $answer->setMeta('ai_chat_provider', 'openai')->setMeta('ai_chat_model', 'gpt-5')
            ->setMeta('ai_chat_usage', '{"total_tokens":3000}')->setMeta('ai_chat_cost', '0.030000');

        $this->persist('second half.', 'general', ['provider' => 'groq', 'model' => 'small', 'usage' => ['total_tokens' => 2000]], continued: $answer);

        $rows = TurnUsageRows::all($answer);
        self::assertSame([['openai:gpt-5', 3000, '0.030000']], array_map(static fn (array $row): array => [$row['modelKey'], $row['totalTokens'], $row['cost']], $rows));
        self::assertSame('{"total_tokens":2000}', $answer->getMeta('ai_chat_usage'));
        self::assertSame('', $answer->getMeta('ai_chat_cost'), 'the recorder writes the cost of the new part');
    }

    public function testAStoppedContinuationKeepsWhatItWroteInItsAnswer(): void
    {
        $answer = (new Message())->setUserId(7)->setDirection('OUT')->setText('First half, ')->setStatus('complete');
        $state = $this->state();
        $state->continued = $answer;
        $relay = new StreamChunkRelay(new SseWriter(captureMode: true), $this->createStub(MediaCancellationStore::class), 7, '4242');
        $relay->responseText = 'second';
        $this->em->expects(self::once())->method('flush');

        $this->persister()->keepUnfinishedContinuation($state, $relay);

        self::assertSame('First half, second', $answer->getText());
    }

    public function testTheModelGoesOnFromTheLastWholeWordAndTheRestJoinsThere(): void
    {
        $answer = (new Message())->setUserId(7)->setDirection('OUT')->setText('blades and arrow')->setStatus('complete');
        $state = $this->state();
        $state->continued = $answer;
        $state->seam = new ContinuationSeam('blades and arrow');
        $relay = new StreamChunkRelay(new SseWriter(captureMode: true), $this->createStub(MediaCancellationStore::class), 7, '4242');

        $this->persister()->beginContinuation($state);
        self::assertSame('blades and ', $answer->getText());

        $relay->responseText = 'arrowheads';
        $this->persister()->keepUnfinishedContinuation($state, $relay);
        self::assertSame('blades and arrowheads', $answer->getText());
    }

    public function testAContinuationThatWroteNothingGivesTheAnswerItsLastWordBack(): void
    {
        $answer = (new Message())->setUserId(7)->setDirection('OUT')->setText('blades and arrow')->setStatus('complete');
        $state = $this->state();
        $state->continued = $answer;
        $state->seam = new ContinuationSeam('blades and arrow');
        $relay = new StreamChunkRelay(new SseWriter(captureMode: true), $this->createStub(MediaCancellationStore::class), 7, '4242');

        $this->persister()->beginContinuation($state);
        $this->persister()->keepUnfinishedContinuation($state, $relay);

        self::assertSame('blades and arrow', $answer->getText());
    }

    public function testAStoppedTurnThatContinuesNothingStoresNothing(): void
    {
        $relay = new StreamChunkRelay(new SseWriter(captureMode: true), $this->createStub(MediaCancellationStore::class), 7, '4242');
        $relay->responseText = 'second';
        $this->em->expects(self::never())->method('flush');

        $this->persister()->keepUnfinishedContinuation($this->state(), $relay);
    }

    /**
     * #3527: the stored answer does not cite a memory the account no longer
     * has. One the turn loaded, and one that still exists, keep their badge.
     */
    public function testTheStoredAnswerDoesNotCiteAMemoryThatIsGone(): void
    {
        $memories = $this->createMock(UserMemoryRepository::class);
        $memories->expects(self::once())->method('findActiveChangeTimes')->with(7)->willReturn([]);

        [$reply] = $this->persist(
            'Deine Lieblingsfarbe ist Teal. [Memory:1796649562357527] Du wohnst in Münster. [Memory:42]',
            'chat',
            ['memories' => [['id' => 42, 'key' => 'city', 'value' => 'Münster']]],
            $this->chat(),
            memories: $memories,
        );

        self::assertSame('Deine Lieblingsfarbe ist Teal. Du wohnst in Münster. [Memory:42]', $reply->text);
        self::assertSame($reply->text, $reply->outgoing->getText());
        // Without the citation nothing shows that the reply states a deleted memory, so it says so itself.
        self::assertSame('1', $reply->outgoing->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
    }

    public function testAReplyThatKeepsItsCitationsIsNotMarked(): void
    {
        $memories = $this->createMock(UserMemoryRepository::class);
        $memories->expects(self::never())->method('findActiveChangeTimes');

        [$reply] = $this->persist('Du wohnst in Münster. [Memory:42]', 'chat', ['memories' => [['id' => 42]]], $this->chat(), memories: $memories);

        self::assertSame('Du wohnst in Münster. [Memory:42]', $reply->text);
        self::assertNull($reply->outgoing->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
    }

    public function testInAChatSeveralPeopleWriteInNoMemoryIsLookedUp(): void
    {
        $memories = $this->createMock(UserMemoryRepository::class);
        $memories->expects(self::never())->method('findActiveChangeTimes');

        $question = (new Message())->setUserId(7)->setChatId(3)->setProviderIndex('WEB')->setText('Welche Farbe mag ich?');

        [$reply] = $this->persist('Teal. [Memory:42]', 'chat', [], $this->chat(), question: $question, shared: true, memories: $memories);

        self::assertSame('Teal. [Memory:42]', $reply->text);
    }

    private function chat(): Chat
    {
        $chat = (new Chat())->setUserId(7);
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, 3);

        return $chat;
    }

    private function reply(?int $chatId, int $userId): Message
    {
        return (new Message())->setUserId($userId)->setChatId($chatId)->setDirection('OUT')->setText('Running')->setStatus('processing');
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array{0: StreamReply, 1: list<array<string, mixed>>, 2: Message}
     */
    private function persist(string $responseText, string $topic, array $metadata = [], ?Chat $chat = null, ?Message $continued = null, ?Message $question = null, bool $shared = false, ?UserMemoryRepository $memories = null): array
    {
        $turn = $this->turn();
        $state = $this->state($turn);
        $state->incoming = $question ?? $state->incoming;
        $state->chat = $chat;
        $state->continued = $continued;
        if (null !== $continued) {
            $state->incoming()->setDirection('IN')->setTopic(Message::CONTINUE_TOPIC)->setStatus('hidden');
        }

        $sse = new SseWriter(captureMode: true);
        $relay = new StreamChunkRelay($sse, $this->createStub(MediaCancellationStore::class), 7, '4242');
        $relay->responseText = $responseText;

        ob_start();
        try {
            $reply = $this->persister($shared, $memories)->persist($sse, $turn, $state, [
                'success' => true,
                'classification' => ['topic' => $topic, 'language' => 'en'],
                'response' => ['content' => $responseText, 'metadata' => $metadata],
            ], $relay);
        } finally {
            $raw = (string) ob_get_clean();
        }

        $frames = [];
        foreach (preg_split("/\n\n+/", trim($raw)) ?: [] as $frame) {
            if (str_starts_with($frame, 'data: ')) {
                $frames[] = json_decode(substr($frame, 6), true);
            }
        }

        return [$reply, $frames, $state->incoming()];
    }

    private function turn(): StreamTurnRequest
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('isMemoriesEnabled')->willReturn(true);

        return new StreamTurnRequest(
            caller: new StreamCaller($user, 'en'),
            chatId: '3',
            trackId: '4242',
            input: new StreamUserInput('Make me slides'),
            options: new StreamTurnOptions(),
        );
    }

    private function state(?StreamTurnRequest $turn = null): StreamTurnState
    {
        $state = new StreamTurnState($turn ?? $this->turn(), new PerfTimer(), ['id' => null, 'name' => null, 'provider' => null]);
        $state->incoming = (new Message())->setUserId(7)->setProviderIndex('WEB')->setText('Make me slides');

        return $state;
    }

    private function persister(bool $shared = false, ?UserMemoryRepository $memories = null): StreamReplyPersister
    {
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturn($this->chat());
        $wall = new ProjectMemoryWall($chats, $shared ? ChatOfOnePerson::joinedByOthers() : ChatOfOnePerson::shared());

        return new StreamReplyPersister(
            $this->em,
            $this->createStub(StreamGeneratedFiles::class),
            new StreamMessageMeta($this->logger, new ReplyMemoryCitations(
                null !== $memories ? new MemoryCitationFilter($memories, $wall, new NullLogger()) : null,
            )),
            $this->createStub(MediaJobRebinder::class),
            $this->logger,
            $wall,
        );
    }
}
