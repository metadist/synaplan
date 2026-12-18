<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\Message;
use App\Entity\User;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamTurnState;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Infrastructure\PerfTimer;
use PHPUnit\Framework\TestCase;

/**
 * Both reply paths (streamed and buffered) close the turn's request the same
 * way: a question takes its classification, the request behind "Continue
 * response" stays hidden so a reload does not show it as a question.
 */
final class StreamTurnStateTest extends TestCase
{
    public function testAQuestionTakesItsClassificationAndIsComplete(): void
    {
        $state = $this->state('CHAT');

        $state->closeRequest(['topic' => 'general', 'language' => 'de']);

        self::assertSame('general', $state->incoming()->getTopic());
        self::assertSame('de', $state->incoming()->getLanguage());
        self::assertSame('complete', $state->incoming()->getStatus());
    }

    public function testTheRequestBehindAContinuationStaysHidden(): void
    {
        $state = $this->state(Message::CONTINUE_TOPIC);
        $state->continued = (new Message())->setDirection('OUT')->setText('First half, ');

        $state->closeRequest(['topic' => 'general', 'language' => 'de']);

        self::assertSame(Message::CONTINUE_TOPIC, $state->incoming()->getTopic());
        self::assertSame('en', $state->incoming()->getLanguage());
        self::assertSame(StreamTurnState::CONTINUATION_STATUS, $state->incoming()->getStatus());
        self::assertTrue($state->incoming()->isContinuationRequest());
    }

    public function testAMissingClassificationKeepsWhatTheRequestHad(): void
    {
        $state = $this->state('CHAT');

        $state->closeRequest([]);

        self::assertSame('CHAT', $state->incoming()->getTopic());
        self::assertSame('en', $state->incoming()->getLanguage());
        self::assertSame('complete', $state->incoming()->getStatus());
    }

    private function state(string $topic): StreamTurnState
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($user, 'en'),
            chatId: '3',
            trackId: '4242',
            input: new StreamUserInput(''),
            options: new StreamTurnOptions(),
        );

        $state = new StreamTurnState($turn, new PerfTimer(), ['id' => null, 'name' => null, 'provider' => null]);
        $state->incoming = (new Message())
            ->setUserId(7)
            ->setDirection('IN')
            ->setTopic($topic)
            ->setLanguage('en')
            ->setStatus(Message::CONTINUE_TOPIC === $topic ? StreamTurnState::CONTINUATION_STATUS : 'processing');

        return $state;
    }
}
