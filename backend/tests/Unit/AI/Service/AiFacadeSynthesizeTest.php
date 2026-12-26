<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Service;

use App\AI\Credential\HiggsfieldCredentialResolver;
use App\AI\Exception\NoSpeakableTextException;
use App\AI\Health\ModelHealthRecorder;
use App\AI\Interface\ReportsSpeechUsageInterface;
use App\AI\Interface\TextToSpeechProviderInterface;
use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallHookInterface;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Pipeline\AiCallResult;
use App\AI\Pipeline\AsAiCallHook;
use App\AI\Service\AiFacade;
use App\AI\Service\ProviderRegistry;
use App\Model\SpeechTokenUsage;
use App\Service\Email\InternalEmailService;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Infrastructure\CircuitBreaker;
use App\Service\ModelConfigService;
use App\Service\Notification\DiscordNotificationService;
use App\Service\Usage\TranscriptionUsageRecorder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Regression for issue #2283: AiFacade sanitizes spoken text and requires language.
 */
final class AiFacadeSynthesizeTest extends TestCase
{
    private ProviderRegistry&MockObject $registry;
    private ModelConfigService&MockObject $modelConfig;
    private CircuitBreaker&MockObject $circuitBreaker;
    private AiFacade $facade;
    private string $uploadDir;

    protected function setUp(): void
    {
        $this->registry = $this->createMock(ProviderRegistry::class);
        $this->modelConfig = $this->createMock(ModelConfigService::class);
        $this->circuitBreaker = $this->createMock(CircuitBreaker::class);
        $this->circuitBreaker->method('execute')
            ->willReturnCallback(fn (callable $cb) => $cb());

        $this->uploadDir = sys_get_temp_dir().'/syn_tts_facade_'.uniqid('', true);
        mkdir($this->uploadDir, 0777, true);

        $this->facade = new AiFacade(
            $this->registry,
            $this->modelConfig,
            $this->circuitBreaker,
            new NullLogger(),
            $this->createMock(UserUploadPathBuilder::class),
            $this->createMock(DiscordNotificationService::class),
            $this->createMock(InternalEmailService::class),
            $this->createMock(CacheInterface::class),
            $this->createMock(CacheItemPoolInterface::class),
            $this->createMock(HiggsfieldCredentialResolver::class),
            $this->createMock(TranscriptionUsageRecorder::class),
            $this->createMock(ModelHealthRecorder::class),
            $this->uploadDir,
        );
    }

    protected function tearDown(): void
    {
        // A call for a user moves its file into folders below the upload folder.
        $left = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->uploadDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($left as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($this->uploadDir);
    }

    public function testSynthesizeSanitizesMarkupAndForwardsLanguage(): void
    {
        $provider = $this->createMock(TextToSpeechProviderInterface::class);
        $provider->method('getName')->willReturn('piper');
        $provider->method('getDefaultModels')->willReturn(['text2sound' => 'en_US-lessac-medium']);
        $provider->expects(self::once())
            ->method('synthesize')
            ->with(
                self::callback(static function (string $text): bool {
                    self::assertStringNotContainsString('<think>', $text);
                    self::assertStringNotContainsString('[Memory:1]', $text);
                    self::assertStringNotContainsString('**', $text);
                    self::assertStringContainsString('Hallo Welt', $text);

                    return true;
                }),
                self::callback(static function (array $opts): bool {
                    return 'de' === ($opts['language'] ?? null);
                }),
            )
            ->willReturnCallback(function (): string {
                $filename = 'tts_'.uniqid('', true).'.mp3';
                file_put_contents($this->uploadDir.'/'.$filename, 'audio');

                return $filename;
            });

        $this->registry->expects(self::once())
            ->method('getTextToSpeechProvider')
            ->willReturn($provider);

        $result = $this->facade->synthesize(
            "<think>secret</think>\n**Hallo** Welt [Memory:1]",
            'de',
            null,
            ['provider' => 'piper'],
        );

        self::assertSame('piper', $result['provider']);
        self::assertArrayHasKey('relativePath', $result);
    }

    /** Gemini TTS is billed by token: what Google reported travels to the writer of the usage row (#4034). */
    public function testTheTokensAProviderReportsAreInTheAnswer(): void
    {
        $provider = $this->createMockForIntersectionOfInterfaces([TextToSpeechProviderInterface::class, ReportsSpeechUsageInterface::class]);
        $provider->method('getName')->willReturn('google');
        $provider->method('getDefaultModels')->willReturn(['text2sound' => 'gemini-3.8-flash-tts']);
        $provider->method('synthesize')->willReturnCallback(fn (): string => $this->storedAudio());
        $provider->expects(self::once())->method('takeSpeechUsage')->willReturn(new SpeechTokenUsage(23, 163, 6.67));
        $this->registry->method('getTextToSpeechProvider')->willReturn($provider);

        $result = $this->facade->synthesize('Hallo Welt', 'de', null, ['provider' => 'google']);

        self::assertSame(10, $result['text_length']);
        self::assertSame(['speech_tokens' => ['text_in' => 23, 'audio_out' => 163], 'audio_seconds' => 6.67], $result['speech_usage']);
        self::assertSame($result['speech_usage'], SpeechTokenUsage::reportedIn($result));
    }

    public function testAProviderThatReportsNoUsageAddsNoneToTheAnswer(): void
    {
        $silent = $this->createMockForIntersectionOfInterfaces([TextToSpeechProviderInterface::class, ReportsSpeechUsageInterface::class]);
        $silent->method('getName')->willReturn('google');
        $silent->method('getDefaultModels')->willReturn(['text2sound' => 'gemini-3.8-flash-tts']);
        $silent->method('synthesize')->willReturnCallback(fn (): string => $this->storedAudio());
        $silent->method('takeSpeechUsage')->willReturn(null);
        $plain = $this->createMock(TextToSpeechProviderInterface::class);
        $plain->method('getName')->willReturn('piper');
        $plain->method('getDefaultModels')->willReturn(['text2sound' => 'en_US-lessac-medium']);
        $plain->method('synthesize')->willReturnCallback(fn (): string => $this->storedAudio());
        $this->registry->method('getTextToSpeechProvider')->willReturnOnConsecutiveCalls($silent, $plain);

        foreach (['google', 'piper'] as $name) {
            $result = $this->facade->synthesize('Hallo Welt', 'de', null, ['provider' => $name]);

            self::assertArrayNotHasKey('speech_usage', $result, $name);
            self::assertSame([], SpeechTokenUsage::reportedIn($result), $name);
        }
    }

    public function testAStreamedCallAsksTheProviderForItsUsageOnlyOnceTheAudioHasRun(): void
    {
        $provider = $this->createMockForIntersectionOfInterfaces([TextToSpeechProviderInterface::class, ReportsSpeechUsageInterface::class]);
        $provider->method('getName')->willReturn('google');
        $provider->method('getStreamContentType')->willReturn('audio/wav');
        $audio = new \ArrayObject();
        $provider->method('synthesizeStream')->willReturn((static function () use ($audio): \Generator {
            yield 'chunk';
            $audio->append('ran to its end');
        })());
        $provider->expects(self::once())->method('takeSpeechUsage')->willReturnCallback(static function () use ($audio): SpeechTokenUsage {
            self::assertCount(1, $audio, 'The provider knows the usage only after the call.');

            return new SpeechTokenUsage(5, 25, 1.0);
        });
        $this->registry->method('getTextToSpeechProvider')->willReturn($provider);

        $result = $this->facade->synthesizeStream('Hallo', 'de', null, ['provider' => 'google']);

        self::assertSame(['characters' => 5], $result['usage']->rowMetadata()['media_usage'], 'Before the audio has run only the text is known.');
        self::assertSame(['chunk'], iterator_to_array($result['generator']));
        self::assertSame(
            ['characters' => 5, 'speech_tokens' => ['text_in' => 5, 'audio_out' => 25], 'audio_seconds' => 1.0],
            $result['usage']->rowMetadata()['media_usage'],
            'What the provider reported is kept for the caller that writes the usage row (#4138).',
        );
    }

    /**
     * The usage row of a stream needs the model it was made with: without the
     * id the row cannot be priced (#4138).
     */
    public function testAStreamedCallNamesTheModelItIsBilledFor(): void
    {
        $this->modelConfig->expects(self::once())->method('getDefaultModel')->with('TEXT2SOUND', 7)->willReturn(451);
        $this->modelConfig->expects(self::once())->method('getProviderForModel')->with(451)->willReturn('google');
        $this->modelConfig->expects(self::once())->method('getModelName')->with(451)->willReturn('gemini-3.8-flash-tts');
        $provider = $this->createMock(TextToSpeechProviderInterface::class);
        $provider->method('getName')->willReturn('google');
        $provider->method('getStreamContentType')->willReturn('audio/wav');
        $provider->expects(self::once())->method('synthesizeStream')
            ->with('Guten Morgen zusammen.', self::callback(static fn (array $options): bool => !\array_key_exists('model_id', $options) && 'gemini-3.8-flash-tts' === $options['model']))
            ->willReturn((static function (): \Generator {
                yield 'chunk';
            })());
        $this->registry->expects(self::once())->method('getTextToSpeechProvider')->with('google')->willReturn($provider);

        $result = $this->facade->synthesizeStream('Guten Morgen zusammen.', 'de', 7);
        iterator_to_array($result['generator']);

        self::assertSame([
            'provider' => 'google',
            'model' => 'gemini-3.8-flash-tts',
            'model_id' => 451,
            'media_usage' => ['characters' => 22],
        ], $result['usage']->rowMetadata());
    }

    /** The default's row prices the default model only: another model a caller names has no id here. */
    public function testAStreamedCallWithAModelOfItsOwnIsNotBilledAtTheDefaultModelsId(): void
    {
        $this->modelConfig->method('getDefaultModel')->willReturn(451);
        $this->modelConfig->method('getProviderForModel')->willReturn('google');
        $this->modelConfig->method('getModelName')->willReturn('gemini-3.8-flash-tts');
        $provider = $this->createStub(TextToSpeechProviderInterface::class);
        $provider->method('getName')->willReturn('google');
        $provider->method('getStreamContentType')->willReturn('audio/wav');
        $provider->method('synthesizeStream')->willReturn((static function (): \Generator {
            yield 'chunk';
        })());
        $this->registry->method('getTextToSpeechProvider')->willReturn($provider);

        $result = $this->facade->synthesizeStream('Guten Morgen zusammen.', 'de', 7, ['model' => 'gemini-4-neon-tts']);
        iterator_to_array($result['generator']);

        self::assertSame('gemini-4-neon-tts', $result['usage']->rowMetadata()['model']);
        self::assertNull($result['usage']->rowMetadata()['model_id']);
    }

    /**
     * The usage row of a call is priced with the id the call carries. The
     * default's id belongs to the default model only (#4147, item 3).
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('calledSpeechModels')]
    public function testACallCarriesTheIdOfTheModelItCalls(array $options, string $model, ?int $modelId): void
    {
        $this->modelConfig->method('getDefaultModel')->willReturn(451);
        $this->modelConfig->method('getProviderForModel')->willReturn('google');
        $this->modelConfig->method('getModelName')->willReturn('gemini-3.8-flash-tts');
        $provider = $this->createMock(TextToSpeechProviderInterface::class);
        $provider->method('getName')->willReturn('google');
        $provider->expects(self::once())->method('synthesize')
            ->with('Guten Morgen zusammen.', self::callback(static fn (array $sent): bool => !\array_key_exists('model_id', $sent) && $model === $sent['model']))
            ->willReturnCallback(fn (): string => $this->storedAudio());
        $this->registry->method('getTextToSpeechProvider')->willReturn($provider);
        /** @var \ArrayObject<int, AiCall> $calls */
        $calls = new \ArrayObject();
        $this->facade->setPipeline(new AiCallPipeline([$this->recordingHook($calls)]));

        $result = $this->facade->synthesize('Guten Morgen zusammen.', 'de', 7, $options);

        self::assertSame($model, $result['model']);
        self::assertSame($modelId, $result['model_id']);
        self::assertCount(1, $calls);
        $call = $calls->getIterator()->current();
        self::assertInstanceOf(AiCall::class, $call);
        self::assertSame($model, $call->model);
        self::assertSame($modelId, $call->options->providerOptions['model_id'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, ?int}>
     */
    public static function calledSpeechModels(): iterable
    {
        yield 'no model named: the default and its id' => [[], 'gemini-3.8-flash-tts', 451];
        yield 'the caller names the default itself' => [['provider' => 'google', 'model' => 'gemini-3.8-flash-tts'], 'gemini-3.8-flash-tts', 451];
        yield 'another model, no id: not the default\'s' => [['provider' => 'google', 'model' => 'gemini-4-neon-tts'], 'gemini-4-neon-tts', null];
        yield 'another model with its own id' => [['provider' => 'google', 'model' => 'gemini-4-neon-tts', 'model_id' => 460], 'gemini-4-neon-tts', 460];
        yield 'an id read from stored job data as text' => [['provider' => 'google', 'model' => 'gemini-4-neon-tts', 'model_id' => '460'], 'gemini-4-neon-tts', 460];
        yield 'a job without an id (null) and another model' => [['provider' => 'google', 'model' => 'gemini-4-neon-tts', 'model_id' => null], 'gemini-4-neon-tts', null];
        yield 'a job without an id (null) and the default model' => [['model' => 'gemini-3.8-flash-tts', 'model_id' => null], 'gemini-3.8-flash-tts', 451];
        yield 'an id that is none (0) and another model' => [['model' => 'gemini-4-neon-tts', 'model_id' => 0], 'gemini-4-neon-tts', null];
    }

    /** Without a signed-in user there is no default to read: the caller's id is the only one. */
    public function testACallWithoutAUserCarriesOnlyTheIdItIsGiven(): void
    {
        $this->modelConfig->expects(self::never())->method('getDefaultModel');
        $provider = $this->createStub(TextToSpeechProviderInterface::class);
        $provider->method('getName')->willReturn('google');
        $provider->method('synthesize')->willReturnCallback(fn (): string => $this->storedAudio());
        $this->registry->method('getTextToSpeechProvider')->willReturn($provider);

        $named = $this->facade->synthesize('Hallo Welt', 'de', null, ['provider' => 'google', 'model' => 'gemini-4-neon-tts', 'model_id' => 460]);
        $unnamed = $this->facade->synthesize('Hallo Welt', 'de', null, ['provider' => 'google', 'model' => 'gemini-4-neon-tts']);

        self::assertSame(460, $named['model_id']);
        self::assertNull($unnamed['model_id']);
    }

    /**
     * @param \ArrayObject<int, AiCall> $calls
     */
    private function recordingHook(\ArrayObject $calls): AiCallHookInterface
    {
        return new #[AsAiCallHook(priority: 100)] class($calls) implements AiCallHookInterface {
            /** @param \ArrayObject<int, AiCall> $calls */
            public function __construct(private readonly \ArrayObject $calls)
            {
            }

            public function before(AiCall $call): AiCall
            {
                $this->calls->append($call);

                return $call;
            }

            public function after(AiCall $call, AiCallResult $result): void
            {
            }
        };
    }

    private function storedAudio(): string
    {
        $filename = 'tts_'.uniqid('', true).'.wav';
        file_put_contents($this->uploadDir.'/'.$filename, 'audio');

        return $filename;
    }

    public function testSynthesizeRejectsEmptyLanguage(): void
    {
        $this->registry->expects(self::never())->method('getTextToSpeechProvider');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('TTS language is required');

        $this->facade->synthesize('Hello', '  ', null, ['provider' => 'piper']);
    }

    public function testSynthesizeRejectsThinkOnlyTextWithoutCallingProvider(): void
    {
        $provider = $this->createMock(TextToSpeechProviderInterface::class);
        $provider->method('getName')->willReturn('piper');
        $provider->expects(self::never())->method('synthesize');

        $this->registry->expects(self::once())
            ->method('getTextToSpeechProvider')
            ->willReturn($provider);

        $this->expectException(NoSpeakableTextException::class);

        $this->facade->synthesize(
            '<think>internal reasoning only</think>',
            'de',
            null,
            ['provider' => 'piper'],
        );
    }

    public function testSynthesizeStreamRejectsCodeOnlyTextWithoutCallingProvider(): void
    {
        $provider = $this->createMock(TextToSpeechProviderInterface::class);
        $provider->method('getName')->willReturn('piper');
        $provider->expects(self::never())->method('synthesizeStream');

        $this->registry->expects(self::once())
            ->method('getTextToSpeechProvider')
            ->willReturn($provider);

        $this->expectException(NoSpeakableTextException::class);

        $this->facade->synthesizeStream(
            "```\nconsole.log('hi');\n```",
            'en',
            null,
            ['provider' => 'piper'],
        );
    }

    public function testSynthesizeStreamSanitizesAndForwardsLanguage(): void
    {
        $provider = $this->createMock(TextToSpeechProviderInterface::class);
        $provider->method('getName')->willReturn('piper');
        $provider->method('supportsStreaming')->willReturn(true);
        $provider->method('getStreamContentType')->willReturn('audio/webm');
        $provider->expects(self::once())
            ->method('synthesizeStream')
            ->with(
                'Clean sentence',
                self::callback(static function (array $opts): bool {
                    return 'fr' === ($opts['language'] ?? null);
                }),
            )
            ->willReturn((static function (): \Generator {
                yield 'chunk';
            })());

        $this->registry->expects(self::once())
            ->method('getTextToSpeechProvider')
            ->willReturn($provider);

        $result = $this->facade->synthesizeStream(
            "```code```\nClean sentence",
            'fr',
            null,
            ['provider' => 'piper'],
        );

        self::assertSame('piper', $result['provider']);
        self::assertSame(['chunk'], iterator_to_array($result['generator']));
    }
}
