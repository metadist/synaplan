<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\WhatsApp\Turn;

use App\AI\Pipeline\UsageHookConfig;
use App\AI\Pipeline\UsageHookMode;
use App\AI\Service\AiFacade;
use App\DTO\WhatsApp\IncomingMessageDto;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Model\SpeechTokenUsage;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Media\SpokenReply;
use App\Service\Notification\DiscordNotificationService;
use App\Service\RateLimitService;
use App\Service\Usage\AiPipelineMeter;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\LegacyUsageWriter;
use App\Service\Usage\RecordedUsage;
use App\Service\WhatsApp\Turn\InboundWhatsApp;
use App\Service\WhatsApp\Turn\StoredWhatsAppMessage;
use App\Service\WhatsApp\Turn\WhatsAppAnswer;
use App\Service\WhatsApp\Turn\WhatsAppAnswerStore;
use App\Service\WhatsApp\Turn\WhatsAppReplyDelivery;
use App\Service\WhatsApp\WhatsAppService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class WhatsAppReplyDeliveryTest extends TestCase
{
    /** @var list<array{string, string}> */
    private array $sent = [];
    /** @var list<array{string, string, array<string, string>|string|null}> the text, the channel's id, and the file or the speech */
    private array $stored = [];
    /** @var list<array{int, string, array<string, mixed>}> the usage rows, as [account, action, metadata] */
    private array $rows = [];
    private int $synthesized = 0;
    /** @var list<array{int, string}> speech that did not reach the phone, by the account whose folder holds it */
    private array $dropped = [];

    protected function tearDown(): void
    {
        LegacyUsageWriter::bind(null);
        UsageHookConfig::setModeOverride(null);
    }

    public function testAVoiceNoteIsAnsweredWithSpeech(): void
    {
        self::assertTrue($this->deliver(answersBySpeech: true));

        self::assertSame([['audio', 'https://app.example.com/api/v1/files/uploads/7/tts/answer.mp3']], $this->sent);
        self::assertSame([['Answer', 'wamid.1', '/api/v1/files/uploads/7/tts/answer.mp3 by google']], $this->stored);
    }

    public function testSpeechThePhoneDoesNotGetIsDroppedAndTheTextGoesOut(): void
    {
        self::assertTrue($this->deliver(answersBySpeech: true, mediaFails: true, effectiveUserId: 99));

        self::assertSame(['audio', 'text'], array_column($this->sent, 0));
        self::assertSame([['Answer', 'wamid.2', null]], $this->stored);
        self::assertSame([[99, '7/tts/answer.mp3']], $this->dropped);
    }

    public function testSpeechThatCannotBeSynthesizedFallsBackToText(): void
    {
        self::assertTrue($this->deliver(answersBySpeech: true, synthesizes: false));

        self::assertSame([['text', 'Answer']], $this->sent);
        self::assertSame([['Answer', 'wamid.1', null]], $this->stored);
        self::assertSame([], $this->rows, 'Speech that was not made is not billed.');
    }

    /**
     * The spoken reply is made on the operator's key: it leaves one `AUDIOS`
     * row with its model and what it spoke, like the voice reply of a mail (#4138).
     */
    public function testASpokenReplyLeavesOneAudioRow(): void
    {
        self::assertTrue($this->deliver(answersBySpeech: true));

        self::assertSame([[7, 'AUDIOS', [
            'provider' => 'google',
            'model' => 'gemini-3.8-flash-tts',
            'model_id' => 451,
            'source' => 'WHATSAPP',
            'media_usage' => ['characters' => 6, 'speech_tokens' => ['text_in' => 2, 'audio_out' => 12], 'audio_seconds' => 0.5],
        ]]], $this->rows);
    }

    /** The row is written for speech that was made, also when Meta then refuses the audio. */
    public function testSpeechThatDoesNotReachThePhoneIsStillBilled(): void
    {
        self::assertTrue($this->deliver(answersBySpeech: true, mediaFails: true));

        self::assertSame(['audio', 'text'], array_column($this->sent, 0));
        self::assertSame(['AUDIOS'], array_column($this->rows, 1));
    }

    public function testASenderWithoutAudioAllowanceIsAnsweredInTextAndNoSpeechIsMade(): void
    {
        self::assertTrue($this->deliver(answersBySpeech: true, audioAllowed: false));

        self::assertSame([['text', 'Answer']], $this->sent);
        self::assertSame(0, $this->synthesized, 'The provider must not be called for an account at its limit.');
        self::assertSame([], $this->rows);
    }

    /**
     * An anonymous sender's speech is made under the shared WhatsApp account.
     * With the usage hook on, the hook wrote the row of that call: a row for
     * the sender would bill the same speech twice.
     */
    public function testNoSecondRowForAnAnonymousSenderWhenTheHookBillsTheCall(): void
    {
        $this->bindMeter(UsageHookMode::On);

        self::assertTrue($this->deliver(answersBySpeech: true, effectiveUserId: 99));

        self::assertSame([['audio', 'https://app.example.com/api/v1/files/uploads/7/tts/answer.mp3']], $this->sent);
        self::assertSame([], $this->rows);
    }

    public function testAnAnonymousSendersSpeechIsBilledToTheSenderWhileTheHookWritesNothing(): void
    {
        $this->bindMeter(UsageHookMode::Legacy);

        self::assertTrue($this->deliver(answersBySpeech: true, effectiveUserId: 99));

        self::assertSame([7], array_column($this->rows, 0));
    }

    public function testTextSentBeforeADocumentThatFailsIsStoredOnceAndNotResent(): void
    {
        self::assertTrue($this->deliver(file: ['path' => '/api/v1/files/uploads/7/plan.ics', 'type' => 'document'], mediaFails: true));

        self::assertSame(['text', 'document'], array_column($this->sent, 0));
        self::assertSame([['Answer', 'wamid.1', null]], $this->stored);
    }

    public function testNothingReachesThePhoneWhenEverySendFails(): void
    {
        self::assertFalse($this->deliver(textFails: true));

        self::assertSame([['text', 'Answer']], $this->sent);
        self::assertSame([], $this->stored);
    }

    /**
     * @param array{path: string, type: string}|null $file
     */
    private function deliver(bool $answersBySpeech = false, ?array $file = null, bool $synthesizes = true, bool $mediaFails = false, bool $textFails = false, bool $audioAllowed = true, int $effectiveUserId = 7): bool
    {
        $whatsApp = $this->createStub(WhatsAppService::class);
        $whatsApp->method('sendMessage')->willReturnCallback(function (string $to, string $text) use ($textFails): array {
            $this->sent[] = ['text', $text];

            return $textFails ? ['success' => false, 'error' => 'Meta refused'] : ['success' => true, 'message_id' => 'wamid.'.count($this->sent)];
        });
        $whatsApp->method('sendMedia')->willReturnCallback(function (string $to, string $type, string $url) use ($mediaFails): array {
            $this->sent[] = [$type, $url];

            return $mediaFails ? ['success' => false, 'error' => 'Meta refused'] : ['success' => true, 'message_id' => 'wamid.'.count($this->sent)];
        });
        $answers = $this->createStub(WhatsAppAnswerStore::class);
        $answers->method('store')->willReturnCallback(function (User $user, IncomingMessageDto $dto, string $text, string $externalId, ?Chat $chat = null, ?array $searchResults = null, ?array $generatedFile = null, ?array $metadata = null, ?array $classification = null, ?SpokenReply $spoken = null): void {
            $this->stored[] = [$text, $externalId, null !== $spoken ? $spoken->url().' by '.$spoken->provider : $generatedFile];
        });
        $answers->method('dropSpeech')->willReturnCallback(function (SpokenReply $spoken, int $userId): void {
            $this->dropped[] = [$userId, $spoken->relativePath];
        });
        $ai = $this->createStub(AiFacade::class);
        $ai->method('synthesize')->willReturnCallback(function () use ($synthesizes): array {
            ++$this->synthesized;
            if (!$synthesizes) {
                throw new \RuntimeException('No voice for this language.');
            }

            return [
                'relativePath' => '7/tts/answer.mp3',
                'provider' => 'google',
                'model' => 'gemini-3.8-flash-tts',
                'model_id' => 451,
                'text_length' => 6,
                SpeechTokenUsage::RESULT_KEY => ['speech_tokens' => ['text_in' => 2, 'audio_out' => 12], 'audio_seconds' => 0.5],
            ];
        });
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $dto = IncomingMessageDto::fromPayload(
            ['from' => '491701234567', 'id' => 'wamid.in', 'timestamp' => '1700000000', 'type' => $answersBySpeech ? 'audio' : 'text'],
            ['metadata' => ['phone_number_id' => '1098765']],
        );
        $delivery = new WhatsAppReplyDelivery(
            $whatsApp,
            $answers,
            $this->limits($audioAllowed),
            $this->createStub(DiscordNotificationService::class),
            $ai,
            new UserUploadPathBuilder(),
            new NullLogger(),
            'https://app.example.com',
            sys_get_temp_dir().'/whatsapp-delivery-test',
        );

        return $delivery->deliver(
            new InboundWhatsApp($dto, $user, 7 !== $effectiveUserId, $effectiveUserId, $answersBySpeech, null),
            new StoredWhatsAppMessage(new Chat(), new Message()),
            new WhatsAppAnswer('Answer', 'Answer', 'Answer', null !== $file ? ['file' => $file] : [], null, null),
        );
    }

    private function limits(bool $audioAllowed): RateLimitService
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturnCallback(static fn (User $user, string $action): array => ['allowed' => 'AUDIOS' !== $action || $audioAllowed]);
        $limits->method('recordUsage')->willReturnCallback(function (User $user, string $action, array $metadata): RecordedUsage {
            $this->rows[] = [(int) $user->getId(), $action, $metadata];

            return new RecordedUsage('0.000000', '0.000000', 0, 0, 0);
        });

        return $limits;
    }

    /** The meter the usage writer asks which mode the hook is in. */
    private function bindMeter(UsageHookMode $mode): void
    {
        UsageHookConfig::setModeOverride($mode);
        new AiPipelineMeter(
            $this->createStub(RateLimitService::class),
            $this->createStub(CostCalculationService::class),
            $this->createStub(UserRepository::class),
            $this->createStub(ModelRepository::class),
            new UsageHookConfig(),
        );
    }
}
