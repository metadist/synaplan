<?php

declare(strict_types=1);

namespace App\Tests\Plugin\SynaScriber;

use Plugin\SynaScriber\Service\SpeechLanguages;
use Plugin\SynaScriber\Service\SpeechOptions;

final class SpeechSettingsTest extends PluginTestCase
{
    public function testAnInstallFromBeforeKeepsItsKindOfServer(): void
    {
        self::assertSame(SpeechOptions::SERVER_WHISPER_CPP, $this->settings()->sttServer());
        self::assertSame(SpeechOptions::SERVER_API, $this->settings(['stt_model' => 'openai/whisper-large-v3-turbo'])->sttServer());
        self::assertSame(SpeechOptions::SERVER_WHISPER_CPP, $this->settings(['stt_model' => 'large-v3', 'stt_server' => 'whispercpp'])->sttServer());
        self::assertSame(SpeechOptions::QUALITY_BALANCED, $this->settings()->sttQuality());
    }

    public function testTheSpeechSettingsAreStoredCleanAndShown(): void
    {
        $settings = $this->settings();
        $settings->update(['stt_server' => 'OpenAI', 'stt_quality' => 'accurate', 'stt_words' => "Synaplan\nOpenTalk"]);

        self::assertSame(SpeechOptions::SERVER_API, $settings->sttServer());
        self::assertSame(SpeechOptions::QUALITY_ACCURATE, $settings->sttQuality());
        self::assertSame('Synaplan, OpenTalk', $settings->sttWords());
        $view = $settings->publicView();
        self::assertSame(SpeechOptions::SERVER_API, $view['stt_server']);
        self::assertSame(SpeechOptions::QUALITY_ACCURATE, $view['stt_quality']);
        self::assertSame('Synaplan, OpenTalk', $view['stt_words']);
    }

    public function testAnEmptyServerGoesBackToTheGuess(): void
    {
        $settings = $this->settings(['stt_server' => 'openai']);
        $settings->update(['stt_server' => '']);

        self::assertSame(SpeechOptions::SERVER_WHISPER_CPP, $settings->sttServer());
    }

    public function testOneRefusedValueStoresNothing(): void
    {
        $settings = $this->settings();
        try {
            $settings->update(['stt_words' => 'Synaplan', 'stt_quality' => 'best']);
            self::fail('An unknown quality was stored.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('stt_quality', $e->getMessage());
        }

        self::assertSame('', $settings->sttWords());
    }

    public function testEveryWhisperLanguageAndAutoCanBeOffered(): void
    {
        $settings = $this->settings();
        $settings->update(['languages' => ['auto', 'de', 'yue', 'haw', 'de'], 'default_language' => 'auto']);

        self::assertSame(['auto', 'de', 'yue', 'haw'], $settings->languages());
        self::assertSame('auto', $settings->defaultLanguage());
        self::assertCount(100, SpeechLanguages::CODES);
    }

    public function testALanguageWhisperDoesNotKnowIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"xx"');

        $this->settings()->update(['languages' => ['de', 'xx']]);
    }
}
