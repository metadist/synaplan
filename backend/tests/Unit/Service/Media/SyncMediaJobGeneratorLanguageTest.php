<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\AI\Service\AiFacade;
use App\Service\Media\MediaJob;
use App\Service\Media\SyncMediaJobGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Async audio jobs must carry an explicit language (#2283).
 */
final class SyncMediaJobGeneratorLanguageTest extends TestCase
{
    public function testGenerateAudioFailsLoudlyWithoutLanguage(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->expects(self::never())->method('synthesize');

        $generator = new SyncMediaJobGenerator(
            $aiFacade,
            $this->createMock(\App\Service\File\UserUploadPathBuilder::class),
            $this->createMock(HttpClientInterface::class),
            new NullLogger(),
            '/tmp',
        );

        $job = new MediaJob();
        $job->setUserId(7);
        $job->setType(MediaJob::TYPE_AUDIO);
        $job->setProvider('piper');
        $job->setPrompt('Hallo');
        $job->setOptions([]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing language');

        $generator->generate($job);
    }

    public function testGenerateAudioPassesJobLanguageToFacade(): void
    {
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->expects(self::once())
            ->method('synthesize')
            ->with('Hallo Welt', 'de', 7, self::callback(static function (array $opts): bool {
                return 'piper' === ($opts['provider'] ?? null)
                    && 'piper-multi' === ($opts['model'] ?? null)
                    && 140 === ($opts['model_id'] ?? null)
                    && 'mp3' === ($opts['format'] ?? null);
            }))
            ->willReturn([
                'relativePath' => '7/tts.mp3',
                'provider' => 'piper',
                'model' => 'de_DE-kerstin-low',
            ]);

        $generator = new SyncMediaJobGenerator(
            $aiFacade,
            $this->createMock(\App\Service\File\UserUploadPathBuilder::class),
            $this->createMock(HttpClientInterface::class),
            new NullLogger(),
            '/tmp',
        );

        $job = new MediaJob();
        $job->setUserId(7);
        $job->setType(MediaJob::TYPE_AUDIO);
        $job->setProvider('piper');
        $job->setModel('piper-multi');
        $job->setModelId(140);
        $job->setPrompt('Hallo Welt');
        $job->setOptions(['lang' => 'de']);

        $result = $generator->generate($job);

        self::assertSame('audio', $result['file']['type']);
        self::assertSame('/api/v1/files/uploads/7/tts.mp3', $result['file']['url']);
    }

    /**
     * A detached job stashes the characters of its text. Gemini TTS is billed
     * by token (#4034): the tokens of the answer join the stashed usage, which
     * MediaJobUsageRecorder bills once the job is done.
     */
    public function testTheTokensOfTheAnswerJoinTheUsageTheJobIsBilledBy(): void
    {
        $job = $this->audioJob(['lang' => 'de', 'media_usage' => ['characters' => 10]]);

        $this->generatorFor([
            'relativePath' => '7/tts.wav',
            'provider' => 'google',
            'model' => 'gemini-3.8-flash-tts',
            'speech_usage' => ['speech_tokens' => ['text_in' => 3, 'audio_out' => 25], 'audio_seconds' => 1.0],
        ])->generate($job);

        self::assertSame(
            ['speech_tokens' => ['text_in' => 3, 'audio_out' => 25], 'audio_seconds' => 1.0, 'characters' => 10],
            $job->getOptions()['media_usage'],
        );
    }

    public function testAProviderThatReportsNoTokensLeavesTheStashedUsageAsItIs(): void
    {
        $job = $this->audioJob(['lang' => 'de', 'media_usage' => ['characters' => 10]]);
        $unbilled = $this->audioJob(['lang' => 'de']);

        $this->generatorFor(['relativePath' => '7/tts.mp3', 'provider' => 'piper', 'model' => 'de_DE-kerstin-low'])->generate($job);
        $this->generatorFor([
            'relativePath' => '7/tts.wav',
            'provider' => 'google',
            'model' => 'gemini-3.8-flash-tts',
            'speech_usage' => ['audio_seconds' => 1.0],
        ])->generate($unbilled);

        self::assertSame(['characters' => 10], $job->getOptions()['media_usage']);
        self::assertArrayNotHasKey('media_usage', $unbilled->getOptions(), 'A job that is not billed stays unbilled.');
    }

    /**
     * @param array<string, mixed> $answer the answer of AiFacade::synthesize()
     */
    private function generatorFor(array $answer): SyncMediaJobGenerator
    {
        $aiFacade = $this->createStub(AiFacade::class);
        $aiFacade->method('synthesize')->willReturn($answer);

        return new SyncMediaJobGenerator(
            $aiFacade,
            $this->createStub(\App\Service\File\UserUploadPathBuilder::class),
            $this->createStub(HttpClientInterface::class),
            new NullLogger(),
            '/tmp',
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function audioJob(array $options): MediaJob
    {
        $job = new MediaJob();
        $job->setUserId(7);
        $job->setType(MediaJob::TYPE_AUDIO);
        $job->setProvider('google');
        $job->setModel('gemini-3.8-flash-tts');
        $job->setPrompt('Hallo Welt');
        $job->setOptions($options);

        return $job;
    }
}
