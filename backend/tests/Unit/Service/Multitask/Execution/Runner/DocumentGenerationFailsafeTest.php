<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\AI\Exception\ProviderException;
use App\Entity\Message;
use App\Service\Document\ChatDocumentOutput;
use App\Service\Exception\StreamCancelledException;
use App\Service\File\UnreadSourceGuard;
use App\Service\Media\MediaCancellationStore;
use App\Service\Message\Handler\ChatHandler;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\Recovery\ModelFallbackRunner;
use App\Service\Multitask\Execution\Runner\DocumentGenerationRunner;
use App\Service\Multitask\Execution\TurnStop;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Vision\VisionAttachmentEncoder;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TimeoutException;

/**
 * A document step whose model does not deliver: the answer is read as a
 * stream, the failure is one plain sentence, and the step says whether
 * another model is worth a try.
 */
final class DocumentGenerationFailsafeTest extends TestCase
{
    private const PROMPT = 'Schreibe den Businessplan als Word-Datei';
    private const STALLED = 'Google chat error: Idle timeout reached for "https://generativelanguage.googleapis.com/v1beta/models/gemini:generateContent".';

    public function testTheAnswerIsReadAsAStream(): void
    {
        $options = null;
        $classification = null;
        $handler = $this->createMock(ChatHandler::class);
        $handler->expects(self::once())->method('handle')->willReturnCallback(
            static function (Message $message, array $thread, array $seenClassification, ?callable $progress, array $seenOptions) use (&$options, &$classification): array {
                $options = $seenOptions;
                $classification = $seenClassification;

                return ['metadata' => ['generated_file' => ['path' => '1/plan.docx', 'filename' => 'plan.docx']]];
            },
        );

        $result = $this->runner($handler)->run($this->node(), $this->context());

        self::assertTrue($result->isSuccessful());
        self::assertIsCallable($options['heartbeat'] ?? null);
        self::assertArrayNotHasKey('model_id', (array) $classification);
    }

    public function testAStalledProviderIsOnePlainSentenceAndWorthAnotherModel(): void
    {
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willThrowException(
            new ProviderException(self::STALLED, 'google', ['stage' => 'chat'], 0, new TimeoutException('Idle timeout reached')),
        );

        $result = $this->runner($handler)->run($this->node(), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertTrue($result->isExplainedFailure());
        self::assertTrue($result->isReportableFailure());
        self::assertSame(
            'Ich konnte das Dokument nicht erstellen: Das KI-Modell hat nicht rechtzeitig geantwortet. Bitte versuche es in ein paar Minuten noch einmal.',
            $result->error,
        );
        self::assertSame(
            ['retryable' => true, 'provider' => 'google', 'model_id' => null, 'reason' => 'timeout'],
            $result->metadata[ModelFallbackRunner::META_FAILURE],
        );
    }

    public function testAMissingKeyIsNotWorthAnotherModel(): void
    {
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willThrowException(ProviderException::missingApiKey('google', 'EXAMPLE_KEY_NAME'));

        $result = $this->runner($handler)->run($this->node(), $this->context('en'));

        self::assertSame(
            'I could not create the document: the AI model is not available right now. Please try again in a few minutes.',
            $result->error,
        );
        self::assertFalse($result->metadata[ModelFallbackRunner::META_FAILURE]['retryable']);
        self::assertStringNotContainsString('EXAMPLE_KEY_NAME', (string) $result->error);
    }

    public function testAnErrorOfOurOwnIsNotBlamedOnTheModel(): void
    {
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willThrowException(new \LogicException('Undefined array key "prompt"'));

        $result = $this->runner($handler)->run($this->node(), $this->context('en'));

        self::assertSame('I could not create the document: something went wrong on our side. Please try again.', $result->error);
        self::assertFalse($result->metadata[ModelFallbackRunner::META_FAILURE]['retryable']);
    }

    public function testAnAnswerWithoutAFileNamesTheModelThatAnswered(): void
    {
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willReturn(['content' => 'Here is your plan …', 'metadata' => ['model_id' => 31, 'provider' => 'google']]);

        $result = $this->runner($handler)->run($this->node(), $this->context('en'));

        self::assertFalse($result->isSuccessful());
        self::assertSame('I could not create the document: the AI model did not return a usable file. Please try again.', $result->error);
        self::assertSame(
            ['retryable' => true, 'provider' => null, 'model_id' => 31, 'reason' => 'no_file'],
            $result->metadata[ModelFallbackRunner::META_FAILURE],
        );
    }

    public function testAnotherModelIsUsedWhenTheStepRunsAgain(): void
    {
        $classification = null;
        $handler = $this->createMock(ChatHandler::class);
        $handler->expects(self::once())->method('handle')->willReturnCallback(
            static function (Message $message, array $thread, array $seenClassification) use (&$classification): array {
                $classification = $seenClassification;

                return ['metadata' => ['generated_file' => ['path' => '1/plan.docx', 'filename' => 'plan.docx'], 'model_id' => 40]];
            },
        );

        $result = $this->runner($handler)->runWithModel($this->node(), $this->context(), 40);

        self::assertTrue($result->isSuccessful());
        self::assertSame(40, $classification['model_id'] ?? null);
        self::assertSame('document_generation', $classification['intent'] ?? null);
    }

    public function testTheLastFailureSaysThatOtherModelsWereTried(): void
    {
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willThrowException(
            new ProviderException('OpenAI chat error: upstream timed out', 'openai', ['stage' => 'chat'], 0, new TimeoutException('Idle timeout reached')),
        );

        $result = $this->runner($handler)->runWithModel($this->node(), $this->context('en'), 40);

        self::assertSame(
            'I could not create the document: the AI model did not answer in time, and neither did the other models I tried. Please try again in a few minutes.',
            $result->error,
        );
        self::assertSame(40, $result->metadata[ModelFallbackRunner::META_FAILURE]['model_id']);
        self::assertSame('openai', $result->metadata[ModelFallbackRunner::META_FAILURE]['provider']);
    }

    public function testStopIsNoticedWhileTheAnswerStreams(): void
    {
        $stops = new MediaCancellationStore(new ArrayAdapter());
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willReturnCallback(
            static function (Message $message, array $thread, array $classification, ?callable $progress, array $options) use ($stops): array {
                $options['heartbeat']();
                $stops->requestCancel(1, 'track-7');
                $options['heartbeat']();

                return ['metadata' => ['generated_file' => ['path' => '1/plan.docx', 'filename' => 'plan.docx']]];
            },
        );

        $this->expectException(StreamCancelledException::class);

        $this->runner($handler, new TurnStop($stops))->run($this->node(), $this->context('de', 'track-7'));
    }

    public function testStopThatAProviderWrappedIsStillStop(): void
    {
        $stops = new MediaCancellationStore(new ArrayAdapter());
        $stops->requestCancel(1, 'track-7');
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willThrowException(
            new ProviderException('Google streaming error: Stream cancelled by user', 'google', null, 0, new StreamCancelledException('Stream cancelled by user')),
        );

        $this->expectException(StreamCancelledException::class);

        $this->runner($handler, new TurnStop($stops))->run($this->node(), $this->context('de', 'track-7'));
    }

    public function testAnotherTurnsStopDoesNotEndThisStep(): void
    {
        $stops = new MediaCancellationStore(new ArrayAdapter());
        $stops->requestCancel(1, 'track-8');
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willReturnCallback(
            static function (Message $message, array $thread, array $classification, ?callable $progress, array $options): array {
                $options['heartbeat']();

                return ['metadata' => ['generated_file' => ['path' => '1/plan.docx', 'filename' => 'plan.docx']]];
            },
        );

        $result = $this->runner($handler, new TurnStop($stops))->run($this->node(), $this->context('de', 'track-7'));

        self::assertTrue($result->isSuccessful());
    }

    public function testADocumentThatCouldNotBeStoredIsNotTriedWithAnotherModel(): void
    {
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willReturn([
            'content' => '__FILE_GENERATION_FAILED__',
            'metadata' => ['model_id' => 31, 'document_generation' => ['created' => false, 'reason' => ChatDocumentOutput::REASON_NOT_STORED]],
        ]);

        $result = $this->runner($handler)->run($this->node(), $this->context('en'));

        self::assertFalse($result->isSuccessful());
        self::assertSame('I could not create the document: something went wrong on our side. Please try again.', $result->error);
        self::assertFalse($result->metadata[ModelFallbackRunner::META_FAILURE]['retryable']);
        self::assertSame('not_written', $result->metadata[ModelFallbackRunner::META_FAILURE]['reason']);
    }

    public function testADocumentWithAnImageAsksForAModelThatCanSee(): void
    {
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willThrowException(new \RuntimeException('Idle timeout reached'));
        $vision = $this->createStub(VisionAttachmentEncoder::class);
        $vision->method('hasAttachedImages')->willReturn(true);

        $result = $this->runner($handler, vision: $vision)->run($this->node(), $this->context('en'));

        self::assertSame(['vision'], $result->metadata[ModelFallbackRunner::META_FAILURE]['features']);
    }

    public function testStopEndsTheTurnAndIsNotAFailedStep(): void
    {
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willThrowException(new StreamCancelledException('stopped'));

        $this->expectException(StreamCancelledException::class);

        $this->runner($handler)->run($this->node(), $this->context());
    }

    private function runner(ChatHandler $handler, ?TurnStop $stop = null, ?VisionAttachmentEncoder $vision = null): DocumentGenerationRunner
    {
        $guard = $this->createStub(UnreadSourceGuard::class);
        $guard->method('refusalFor')->willReturn(null);

        return new DocumentGenerationRunner($handler, new NullLogger(), $guard, stop: $stop, vision: $vision);
    }

    private function node(): TaskNode
    {
        return new TaskNode('n1', Capability::DocumentGeneration, [], ['prompt' => self::PROMPT]);
    }

    private function context(string $language = 'de', ?string $trackId = null): NodeContext
    {
        $message = new Message();
        $message->setText(self::PROMPT);
        $message->setUserId(1);

        return new NodeContext($message, [], 1, ['language' => $language], null === $trackId ? [] : ['track_id' => $trackId]);
    }
}
