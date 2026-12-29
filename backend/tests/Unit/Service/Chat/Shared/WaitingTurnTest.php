<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Service\Chat\Shared\WaitingTurn;
use App\Service\Chat\Stream\StreamAgain;
use App\Service\Chat\Stream\StreamAgentPin;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamQuote;
use App\Service\Chat\Stream\StreamSavedContext;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a message keeps while it waits for its answer, so that the answer
 * comes out as if it had not waited.
 */
final class WaitingTurnTest extends TestCase
{
    public function testATurnComesBackAsItsPersonAskedForIt(): void
    {
        $person = $this->person();
        $message = $this->message()->setMeta('quoted_text', 'Two metres.')->setMeta('quoted_message_id', '8');
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($person, 'fr', clientCountry: 'FR', clientTimezone: 'Europe/Paris'),
            chatId: '9',
            trackId: '4711',
            input: new StreamUserInput('And how high?', [3], null, new StreamQuote('Two metres.', 8), editOf: 12),
            options: new StreamTurnOptions(
                reasoning: true,
                reasoningEffort: 'high',
                webSearch: true,
                voiceReply: true,
                savedContext: new StreamSavedContext(true, true),
                modelId: '17',
                again: new StreamAgain(5, true),
                fixedTaskPromptTopic: 'mediamaker',
                ragGroupKey: 'folder',
                agent: new StreamAgentPin(6, true, 2),
            ),
        );

        WaitingTurn::keep($message, $turn);
        $back = WaitingTurn::restore($message, $person);

        self::assertNotNull($back);
        self::assertEquals($turn->options, $back->options);
        self::assertEquals($turn->caller, $back->caller);
        self::assertEquals($turn->input->quote, $back->input->quote);
        self::assertSame(['9', '4711', 'And how high?'], [$back->chatId, $back->trackId, $back->input->message]);
        self::assertSame([], $back->input->fileIds, 'its files already hang on the message');
        self::assertSame([31, 12], [$back->input->waitingMessageId, $back->input->editOf]);
        self::assertNotSame('', (string) $back->assignedRunId);
        self::assertNull($back->rateLimitError);
    }

    /** The words stand in the message and nowhere else, so an erased message leaves none behind. */
    public function testItKeepsNoWordsOfThePerson(): void
    {
        $message = $this->message();

        WaitingTurn::keep($message, new StreamTurnRequest(
            caller: new StreamCaller($this->person(), 'fr'),
            chatId: '9',
            trackId: '4711',
            input: new StreamUserInput('And how high?', [3], null, new StreamQuote('Two metres.', 8)),
            options: new StreamTurnOptions(),
        ));

        $kept = json_decode((string) $message->getMeta(WaitingTurn::META), true);
        self::assertIsArray($kept);
        self::assertSame(['uiLanguage', 'clientCountry', 'clientTimezone', 'editOf', 'options'], array_keys($kept));
    }

    /**
     * @return iterable<string, array{0: string|null}>
     */
    public static function brokenNotes(): iterable
    {
        yield 'none' => [null];
        yield 'no JSON' => ['{'];
        yield 'something else' => ['"yes"'];
        yield 'a half one' => ['{"options":"none","uiLanguage":7}'];
        yield 'one that names another message' => ['{"message":"Something else.","chatId":"1","trackId":"1","userId":1,"waitingMessageId":1,"runId":""}'];
    }

    #[DataProvider('brokenNotes')]
    public function testAMessageIsAnsweredEvenWhenItsNoteIsBroken(?string $note): void
    {
        $person = $this->person();
        $message = $this->message();
        if (null !== $note) {
            $message->setMeta(WaitingTurn::META, $note);
        }

        $back = WaitingTurn::restore($message, $person);

        self::assertNotNull($back);
        self::assertEquals(new StreamTurnOptions(), $back->options);
        self::assertSame($person, $back->caller->user);
        self::assertSame('de', $back->caller->uiLanguage, 'the language of the message');
        self::assertSame(['9', '4711', 'And how high?', 31], [$back->chatId, $back->trackId, $back->input->message, $back->input->waitingMessageId]);
        self::assertNull($back->input->quote);
    }

    private function person(): User
    {
        $person = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($person, 12);

        return $person;
    }

    private function message(): Message
    {
        $chat = new Chat();
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, 9);
        $message = (new Message())
            ->setUserId(7)
            ->setAuthorId(12)
            ->setChat($chat)
            ->setTrackingId(4711)
            ->setLanguage('de')
            ->setText('And how high?')
            ->setDirection('IN')
            ->setStatus(Message::STATUS_WAITING);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, 31);

        return $message;
    }
}
