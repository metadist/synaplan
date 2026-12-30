<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Run;

use App\Entity\User;
use App\Service\Chat\Run\ChatTurnJob;
use App\Service\Chat\Run\MemoryRunStream;
use App\Service\Chat\Run\PumpFrames;
use App\Service\Chat\Run\RunReapDecision;
use App\Service\Chat\Run\RunStreamFrameSink;
use App\Service\Chat\Run\RunStreamTail;
use App\Service\Chat\Run\StreamByteBudget;
use App\Service\Chat\Run\StreamJobGuard;
use App\Service\Chat\Run\StreamPumpConfig;
use App\Service\Chat\Stream\AttachToken;
use App\Service\Chat\Stream\RelayProof;
use App\Service\Chat\Stream\StreamAgain;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class StreamHandoffTest extends TestCase
{
    public function testAJobRejectsAProviderKeyAndKeepsASentence(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StreamJobGuard::reject(['api_key' => 'sk-secret']);
    }

    public function testASentenceAboutAuthorizationIsStillAJob(): void
    {
        StreamJobGuard::reject([
            'message' => 'Explain authorization in Symfony.',
        ]);
        $this->addToAssertionCount(1);
    }

    public function testAHeaderLineIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StreamJobGuard::reject(['headers' => ['Authorization: Bearer sk-example']]);
    }

    public function testTheAttachTokenRejectsAWidenedCursorAndAnExpiredToken(): void
    {
        $token = AttachToken::sign('test-secret', 'run-1', 'user:7', 4, 2_000_000_000);
        self::assertTrue(AttachToken::verify('test-secret', $token, 'run-1', 'user:7', 4, 1_900_000_000));
        self::assertFalse(AttachToken::verify('test-secret', $token, 'run-1', 'user:7', 0, 1_900_000_000));
        self::assertFalse(AttachToken::verify('test-secret', $token, 'run-1', 'user:7', 4, 2_000_000_001));
        self::assertFalse(AttachToken::verify('other', $token, 'run-1', 'user:7', 4, 1_900_000_000));
    }

    public function testTheRelayHeaderOneIsNotAProof(): void
    {
        putenv('SYNAPLAN_RELAY_SECRET=s3cret');
        try {
            $proof = new RelayProof();
            $loopback = Request::create('/api/v1/messages/stream', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
            $loopback->headers->set('X-Synaplan-Relay', '1');
            self::assertFalse($proof->accepts($loopback));

            $external = Request::create('/api/v1/messages/stream', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.8']);
            $external->headers->set('X-Synaplan-Relay', 's3cret');
            self::assertFalse($proof->accepts($external));

            $watchdog = Request::create('/api/v1/messages/stream', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
            $watchdog->headers->set('X-Synaplan-Relay', 's3cret');
            self::assertTrue($proof->accepts($watchdog));
        } finally {
            putenv('SYNAPLAN_RELAY_SECRET');
        }
    }

    public function testAQueuedRunPastItsDeadlineFailsAndALivePumpDoesNot(): void
    {
        self::assertTrue(RunReapDecision::shouldFail('queued', 100, 101, true));
        self::assertFalse(RunReapDecision::shouldFail('queued', 100, 100, false));
        self::assertTrue(RunReapDecision::shouldFail('running', 100, 200, false));
        self::assertFalse(RunReapDecision::shouldFail('running', 100, 200, true));
        self::assertFalse(RunReapDecision::shouldFail('complete', 100, 200, false));
    }

    public function testACompleteEventIsTheTerminalFrame(): void
    {
        $stream = new MemoryRunStream();
        $sink = new RunStreamFrameSink($stream, 'run-1');
        $sink->write("data: {\"status\":\"data\",\"chunk\":\"Hi\"}\n\n");
        $sink->write("data: {\"status\":\"complete\"}\n\n");
        $frames = $stream->after('run-1', 0);

        self::assertSame('frame', $frames[0]->kind);
        self::assertSame(1, $frames[0]->seq);
        self::assertSame('terminal', $frames[1]->kind);
        self::assertSame('0-2', $frames[1]->id());
    }

    /** The answer to this message comes later and from somewhere else, so its reader has nothing more to wait for. */
    public function testAMessageThatWaitsEndsTheStream(): void
    {
        self::assertSame('terminal', RunStreamFrameSink::kind("data: {\"status\":\"message_waiting\",\"messageId\":5}\n\n"));
    }

    public function testTheRunLogStopsAtTheByteCapAndKeepsOneGap(): void
    {
        self::assertSame(StreamByteBudget::KEEP, StreamByteBudget::decide(0, 4, 10, false));
        self::assertSame(StreamByteBudget::GAP, StreamByteBudget::decide(6, 5, 10, false));
        self::assertSame(StreamByteBudget::DROP, StreamByteBudget::decide(6, 5, 10, true));

        $stream = new MemoryRunStream(10);
        $stream->append('run-1', 1, 'frame', '123456');
        $stream->append('run-1', 2, 'frame', '12345');
        $stream->append('run-1', 3, 'terminal', 'done');
        $frames = $stream->after('run-1', 0);

        self::assertCount(2, $frames);
        self::assertSame('frame', $frames[0]->kind);
        self::assertSame('gap', $frames[1]->kind);
        self::assertSame(PumpFrames::LOG_CAPPED, $frames[1]->frame);
        self::assertSame(StreamPumpConfig::DEFAULT_MAX_BYTES, (new StreamPumpConfig())->maxBytes());
    }

    public function testSilenceIsFatalOnlyWhenThePumpIsGone(): void
    {
        self::assertFalse(RunStreamTail::quietIsFatal(59.0, 60, false));
        self::assertTrue(RunStreamTail::quietIsFatal(60.0, 60, false));
        self::assertFalse(RunStreamTail::quietIsFatal(120.0, 60, true));
    }

    public function testAGoneClientDoesNotGetASyntheticFailure(): void
    {
        $written = '';
        $checks = 0;
        (new RunStreamTail(new MemoryRunStream(), static fn (string $runId): bool => true))->follow(
            'run-1',
            0,
            static function (string $bytes) use (&$written): void {
                $written .= $bytes;
            },
            static function () use (&$checks): bool {
                return ++$checks > 1;
            },
        );

        self::assertSame('', $written);
    }

    public function testTheTailStopsAtTheTerminalFrame(): void
    {
        $stream = new MemoryRunStream();
        $stream->append('run-1', 1, 'frame', "data: {\"status\":\"data\",\"chunk\":\"Hi\"}\n\n");
        $stream->append('run-1', 2, 'terminal', "data: {\"status\":\"complete\"}\n\n");
        $written = '';
        (new RunStreamTail($stream))->follow('run-1', 1, static function (string $bytes) use (&$written): void {
            $written .= $bytes;
        });

        self::assertStringContainsString('"chunk":"Hi"', $written);
        self::assertStringContainsString('"status":"complete"', $written);
        self::assertStringNotContainsString(PumpFrames::DID_NOT_START, $written);
    }

    public function testAQueuedTurnStillKnowsThatAControlAskedTheAi(): void
    {
        $user = new User();
        foreach ([true, false] as $asksAi) {
            $turn = new StreamTurnRequest(
                caller: new StreamCaller($user, 'en', null),
                chatId: '12',
                trackId: 99,
                input: new StreamUserInput('Hello', [], null, null, asksAi: $asksAi),
                options: new StreamTurnOptions(),
            );

            self::assertSame($asksAi, ChatTurnJob::restore(ChatTurnJob::payload($turn, 'run-9'), $user)?->input->asksAi);
        }
    }

    public function testAQueuedAgainStillLeavesOutTheAnswerItReplaces(): void
    {
        $user = new User();
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($user, 'en', null),
            chatId: '12',
            trackId: 99,
            input: new StreamUserInput('Hello', [], null, null),
            options: new StreamTurnOptions(modelId: '53', again: new StreamAgain(41)),
        );

        $restored = ChatTurnJob::restore(ChatTurnJob::payload($turn, 'run-9'), $user);

        self::assertNotNull($restored);
        self::assertTrue($restored->options->isAgain());
        self::assertSame(41, $restored->options->again?->replaces, 'a queued "Again" read the old answer back into its history');

        $plain = ChatTurnJob::restore(ChatTurnJob::payload(new StreamTurnRequest(
            caller: new StreamCaller($user, 'en', null),
            chatId: '12',
            trackId: 99,
            input: new StreamUserInput('Hello', [], null, null),
            options: new StreamTurnOptions(),
        ), 'run-10'), $user);
        self::assertNotNull($plain);
        self::assertFalse($plain->options->isAgain());

        $unpicked = ChatTurnJob::restore(ChatTurnJob::payload(new StreamTurnRequest(
            caller: new StreamCaller($user, 'en', null),
            chatId: '12',
            trackId: 99,
            input: new StreamUserInput('Hello', [], null, null),
            options: new StreamTurnOptions(again: new StreamAgain(41, false)),
        ), 'run-11'), $user);
        self::assertNotNull($unpicked);
        self::assertFalse($unpicked->options->isAgain(), '"Again" without a model pick is sorted like any message');
        self::assertSame(41, $unpicked->options->again?->replaces);
    }

    public function testAChatTurnRoundTripsWithoutAKey(): void
    {
        $user = new User();
        $id = new \ReflectionProperty(User::class, 'id');
        $id->setValue($user, 7);
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($user, 'de', 'DE', clientTimezone: 'Europe/Berlin'),
            chatId: '12',
            trackId: 99,
            input: new StreamUserInput('Hello', [3], null, null),
            options: new StreamTurnOptions(reasoning: true, webSearch: true, modelId: '53'),
        );
        $payload = ChatTurnJob::payload($turn, 'run-9');
        StreamJobGuard::reject($payload);
        $restored = ChatTurnJob::restore($payload, $user);

        self::assertNotNull($restored);
        self::assertSame('run-9', $restored->assignedRunId);
        self::assertSame('Hello', $restored->input->message);
        self::assertSame([3], $restored->input->fileIds);
        self::assertSame('de', $restored->caller->uiLanguage);
        self::assertSame('Europe/Berlin', $restored->caller->clientTimezone);
        self::assertTrue($restored->options->reasoning);
        self::assertSame('53', $restored->options->modelId);
        self::assertSame('12', $restored->chatId);
        self::assertSame(7, $restored->caller->user->getId());
    }
}
