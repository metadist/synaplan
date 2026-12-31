<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\AI\Service\AiFacade;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\FileRepository;
use App\Service\Chat\Stream\StreamCompleteEvent;
use App\Service\Chat\Stream\StreamMessageMeta;
use App\Service\Chat\Stream\StreamUsageRecorder;
use App\Service\Chat\Stream\VoiceReplyStep;
use App\Service\Media\GeneratedFileRegistrar;
use App\Service\Media\MediaCancellationStore;
use App\Service\RateLimitService;
use App\Service\Realtime\SseWriter;
use App\Service\Usage\RecordedUsage;
use App\Service\Usage\TurnUsageRows;
use App\Service\Usage\UsageStatsService;
use App\Service\Usage\UsageTaximeterConfig;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Voice-reply failure SSE + OUT-message meta contract (#2282).
 */
final class VoiceReplyStepTest extends TestCase
{
    private AiFacade&MockObject $aiFacade;
    private RateLimitService&MockObject $rateLimitService;
    private EntityManagerInterface&MockObject $em;
    private VoiceReplyStep $voiceReply;
    private MediaCancellationStore $stops;
    private FileRepository&MockObject $files;
    private bool $chatIsDeleted = false;

    protected function setUp(): void
    {
        $this->aiFacade = $this->createMock(AiFacade::class);
        $this->rateLimitService = $this->createMock(RateLimitService::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->stops = new MediaCancellationStore(new ArrayAdapter());
        $this->files = $this->createMock(FileRepository::class);

        $chats = $this->createStub(ChatRepository::class);
        $chats->method('isDeleted')->willReturnCallback(fn (): bool => $this->chatIsDeleted);

        $this->voiceReply = new VoiceReplyStep(
            $this->rateLimitService,
            $this->aiFacade,
            $this->em,
            new GeneratedFileRegistrar($this->files, new NullLogger(), '/tmp/upload'),
            new StreamMessageMeta(new NullLogger()),
            new StreamUsageRecorder($this->rateLimitService, $this->createStub(UsageStatsService::class), $this->createStub(UsageTaximeterConfig::class), $this->em),
            new NullLogger(),
            $this->stops,
            $chats,
        );
    }

    public function testAStoppedTurnIsNotReadAloud(): void
    {
        $user = $this->createUser(7);
        $message = $this->createPersistedMessage();
        $this->stops->requestCancel(7, '123');

        $this->rateLimitService->expects(self::never())->method('checkLimit');
        $this->aiFacade->expects(self::never())->method('synthesize');

        $events = $this->invokeProcessVoiceReply($message, $user, 'Hello world.');

        self::assertFalse($this->sseHasStatus($events, 'audio'));
        self::assertFalse($this->sseHasStatus($events, 'voice_reply_failed'));
        self::assertSame(0, $message->getFile());
    }

    /** A deleted chat takes no player any more, so its audio would stay for good. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAStopOrADeletedChatDuringSynthesisKeepsTheReplySilentButCountsTheAudio(bool $isStopped): void
    {
        $user = $this->createUser(7);
        $message = $this->createPersistedMessage();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->aiFacade->method('synthesize')->willReturnCallback(function () use ($isStopped): array {
            if ($isStopped) {
                $this->stops->requestCancel(7, '123');
            }
            $this->chatIsDeleted = !$isStopped;

            return ['relativePath' => '7/audio.mp3', 'provider' => 'openai', 'model' => 'tts-1', 'text_length' => 12];
        });
        $this->rateLimitService->expects(self::once())->method('recordUsage');
        // The unused audio is kept out of sight and left to the reaper.
        $this->files->expects(self::once())->method('save')->with(self::callback(
            static fn (File $file): bool => $file->isEphemeral() && '7/audio.mp3' === $file->getFilePath() && null === $file->getMessageId()
        ));

        $events = $this->invokeProcessVoiceReply($message, $user, 'Hello world.');

        self::assertFalse($this->sseHasStatus($events, 'audio'));
        self::assertSame(0, $message->getFile());
        self::assertNull($message->getFilePath() ?: null);
    }

    public function testProviderErrorEmitsVoiceReplyFailedAndStoresMeta(): void
    {
        $user = $this->createUser(7);
        $message = $this->createPersistedMessage();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->aiFacade->method('synthesize')->willThrowException(new \RuntimeException('No audio data in response'));
        $this->em->expects(self::atLeastOnce())->method('flush');

        $events = $this->invokeProcessVoiceReply($message, $user, 'Hello world.');

        self::assertTrue($this->sseHas($events, 'voice_reply_failed', 'provider_error'));
        self::assertSame('provider_error', $message->getMeta('voice_reply_failed'));
        self::assertFalse($this->sseHasStatus($events, 'audio'));
    }

    public function testRateLimitedEmitsVoiceReplyFailedAndStoresMeta(): void
    {
        $user = $this->createUser(7);
        $message = $this->createPersistedMessage();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => false]);
        $this->aiFacade->expects(self::never())->method('synthesize');
        $this->em->expects(self::atLeastOnce())->method('flush');

        $events = $this->invokeProcessVoiceReply($message, $user, 'Hello world.');

        self::assertTrue($this->sseHas($events, 'voice_reply_failed', 'rate_limited'));
        self::assertSame('rate_limited', $message->getMeta('voice_reply_failed'));
        self::assertFalse($this->sseHasStatus($events, 'tts_generating'));
        self::assertFalse($this->sseHasStatus($events, 'audio'));
    }

    public function testEmptySpeakableTextEmitsVoiceReplyFailedAndStoresMeta(): void
    {
        $user = $this->createUser(7);
        $message = $this->createPersistedMessage();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->aiFacade->expects(self::never())->method('synthesize');
        $this->em->expects(self::atLeastOnce())->method('flush');

        // Markdown / memory badges / code-only content can sanitize to empty.
        $events = $this->invokeProcessVoiceReply($message, $user, "```\n```\n[Memory:1]");

        self::assertTrue($this->sseHas($events, 'voice_reply_failed', 'empty_text'));
        self::assertSame('empty_text', $message->getMeta('voice_reply_failed'));
        self::assertTrue($this->sseHasStatus($events, 'tts_generating'));
        self::assertFalse($this->sseHasStatus($events, 'audio'));
    }

    public function testBlankResponseEmitsEmptyText(): void
    {
        $user = $this->createUser(7);
        $message = $this->createPersistedMessage();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->aiFacade->expects(self::never())->method('synthesize');

        $events = $this->invokeProcessVoiceReply($message, $user, '');

        self::assertTrue($this->sseHas($events, 'voice_reply_failed', 'empty_text'));
        self::assertSame('empty_text', $message->getMeta('voice_reply_failed'));
    }

    public function testZeroTextStillReachesSynthesis(): void
    {
        $user = $this->createUser(7);
        $message = $this->createPersistedMessage();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->aiFacade->expects(self::once())->method('synthesize')->willThrowException(new \RuntimeException('no audio'));

        $events = $this->invokeProcessVoiceReply($message, $user, '0');

        self::assertTrue($this->sseHas($events, 'voice_reply_failed', 'provider_error'));
        self::assertFalse($this->sseHasStatus($events, 'audio'));
    }

    public function testTheSpokenPartOfAContinuedAnswerKeepsTheRowsOfTheEarlierPart(): void
    {
        $message = $this->createPersistedMessage();
        $message->setMeta(TurnUsageRows::KEY, (string) json_encode([['kind' => 'SORT', 'cost' => '0.001000']]));
        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->rateLimitService->method('recordUsage')->willReturn(new RecordedUsage('0.004000', '0.004000', 0, 0, 0));
        $this->aiFacade->method('synthesize')->willReturn(['relativePath' => 'tts.mp3', 'provider' => 'openai', 'model' => 'tts-1', 'text_length' => 12]);

        $this->invokeProcessVoiceReply($message, $this->createUser(7), 'Hello world.');

        self::assertSame(['SORT', 'TTS'], array_column(TurnUsageRows::all($message), 'kind'));
    }

    /** Gemini TTS is billed by token (#4034): what Google reported goes into the usage row. */
    public function testTheTokensTheProviderReportedAreRecordedWithTheCharacters(): void
    {
        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->aiFacade->method('synthesize')->willReturn([
            'relativePath' => 'tts.wav',
            'provider' => 'google',
            'model' => 'gemini-3.8-flash-tts',
            'model_id' => 451,
            'text_length' => 12,
            'speech_usage' => ['speech_tokens' => ['text_in' => 4, 'audio_out' => 30], 'audio_seconds' => 1.2],
        ]);
        $recorded = [];
        $this->rateLimitService->method('recordUsage')->willReturnCallback(static function (User $user, string $action, array $metadata) use (&$recorded): RecordedUsage {
            $recorded[] = [$action, $metadata['model_id'], $metadata['media_usage']];

            return new RecordedUsage('0.000272', '0.000272', 4, 30, 34);
        });

        $this->invokeProcessVoiceReply($this->createPersistedMessage(), $this->createUser(7), 'Hello world.');

        self::assertSame([['AUDIOS', 451, [
            'characters' => 12,
            'speech_tokens' => ['text_in' => 4, 'audio_out' => 30],
            'audio_seconds' => 1.2,
        ]]], $recorded);
    }

    public function testAProviderThatReportsNoTokensIsRecordedByItsCharacters(): void
    {
        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->aiFacade->method('synthesize')->willReturn(['relativePath' => 'tts.mp3', 'provider' => 'openai', 'model' => 'tts-1', 'text_length' => 12]);
        $recorded = [];
        $this->rateLimitService->method('recordUsage')->willReturnCallback(static function (User $user, string $action, array $metadata) use (&$recorded): RecordedUsage {
            $recorded[] = $metadata['media_usage'];

            return new RecordedUsage('0.004000', '0.004000', 0, 0, 0);
        });

        $this->invokeProcessVoiceReply($this->createPersistedMessage(), $this->createUser(7), 'Hello world.');

        self::assertSame([['characters' => 12]], $recorded);
    }

    public function testUsageRecordingFailureAfterDeliveryDoesNotReportVoiceFailure(): void
    {
        $user = $this->createUser(7);
        $message = $this->createPersistedMessage();

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->aiFacade->method('synthesize')->willReturn([
            'relativePath' => 'tts.mp3',
            'provider' => 'piper',
            'model' => 'piper-multi',
            'model_id' => 9,
            'text_length' => 12,
        ]);
        $this->rateLimitService->method('recordUsage')->willThrowException(new \RuntimeException('usage store down'));

        $events = $this->invokeProcessVoiceReply($message, $user, 'Hello world.');

        self::assertTrue($this->sseHasStatus($events, 'audio'));
        self::assertFalse($this->sseHasStatus($events, 'voice_reply_failed'));
        self::assertNull($message->getMeta('voice_reply_failed'));
        self::assertSame(1, $message->getFile());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function invokeProcessVoiceReply(Message $message, User $user, string $responseText): array
    {
        ob_start();
        try {
            $this->voiceReply->run(new SseWriter(captureMode: true), new StreamCompleteEvent(), $message, $user, $responseText, 'en', false, '123');
        } finally {
            $raw = (string) ob_get_clean();
        }

        $events = [];
        foreach (preg_split("/\n\n+/", trim($raw)) ?: [] as $frame) {
            $frame = trim($frame);
            if (!str_starts_with($frame, 'data: ')) {
                continue;
            }
            $decoded = json_decode(substr($frame, 6), true);
            if (\is_array($decoded)) {
                $events[] = $decoded;
            }
        }

        return $events;
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function sseHas(array $events, string $status, string $reason): bool
    {
        foreach ($events as $event) {
            if (($event['status'] ?? null) === $status && ($event['reason'] ?? null) === $reason) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function sseHasStatus(array $events, string $status): bool
    {
        foreach ($events as $event) {
            if (($event['status'] ?? null) === $status) {
                return true;
            }
        }

        return false;
    }

    private function createPersistedMessage(): Message
    {
        $message = new Message();
        $reflection = new \ReflectionProperty(Message::class, 'id');
        $reflection->setValue($message, 42);

        return $message;
    }

    private function createUser(int $id): User
    {
        $user = new User();
        $reflection = new \ReflectionProperty(User::class, 'id');
        $reflection->setValue($user, $id);

        return $user;
    }
}
