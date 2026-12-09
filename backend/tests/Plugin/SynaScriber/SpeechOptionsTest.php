<?php

declare(strict_types=1);

namespace App\Tests\Plugin\SynaScriber;

use PHPUnit\Framework\TestCase;
use Plugin\SynaScriber\Service\SpeechOptions;

final class SpeechOptionsTest extends TestCase
{
    private static function options(
        string $server = SpeechOptions::SERVER_WHISPER_CPP,
        string $quality = SpeechOptions::QUALITY_BALANCED,
        string $words = '',
        string $model = SpeechOptions::DEFAULT_MODEL,
    ): SpeechOptions {
        return new SpeechOptions($server, $model, $quality, $words);
    }

    public function testBalancedSendsWhatEveryServerReads(): void
    {
        self::assertSame(
            ['model' => 'whisper', 'response_format' => 'verbose_json', 'temperature' => '0', 'language' => 'de'],
            self::options()->fields('de'),
        );
    }

    public function testWhisperCppGetsTheQualityPreset(): void
    {
        $fast = self::options(quality: SpeechOptions::QUALITY_FAST)->fields('de');
        self::assertSame('1', $fast['beam_size'], 'Greedy, even on a server started with a beam size.');
        self::assertSame('1', $fast['best_of']);
        self::assertSame('0', $fast['temperature_inc']);

        $accurate = self::options(quality: SpeechOptions::QUALITY_ACCURATE)->fields('de');
        self::assertSame('5', $accurate['beam_size']);
        self::assertSame('5', $accurate['best_of']);
    }

    public function testAnApiGetsNoWhisperCppFields(): void
    {
        $fields = self::options(SpeechOptions::SERVER_API, SpeechOptions::QUALITY_ACCURATE, '', 'openai/whisper-large-v3-turbo')->fields('de');

        self::assertSame(
            ['model' => 'openai/whisper-large-v3-turbo', 'response_format' => 'verbose_json', 'temperature' => '0', 'language' => 'de'],
            $fields,
        );
    }

    public function testDetectAutomaticallyIsSaidToWhisperCppAndLeftOutForAnApi(): void
    {
        self::assertSame('auto', self::options()->fields('auto')['language']);
        self::assertArrayNotHasKey('language', self::options(SpeechOptions::SERVER_API)->fields('auto'));
        self::assertArrayNotHasKey('language', self::options()->fields('xx'));
    }

    public function testTheWordsGoOutAsAFinishedSentence(): void
    {
        self::assertSame('Synaplan, OpenTalk.', self::options(words: 'Synaplan, OpenTalk')->fields('de')['prompt']);
        self::assertSame('Synaplan, OpenTalk.', self::options(words: 'Synaplan, OpenTalk,')->fields('de')['prompt']);
        self::assertSame('Wir nutzen Synaplan!', self::options(words: 'Wir nutzen Synaplan!')->fields('de')['prompt']);
        self::assertSame('Synaplan、オープントーク。', self::options(words: 'Synaplan、オープントーク。')->fields('ja')['prompt']);
        self::assertArrayNotHasKey('prompt', self::options()->fields('de'));
        self::assertArrayNotHasKey('prompt', self::options(words: ', ')->fields('de'));
    }

    public function testWordsBecomeOneCleanLine(): void
    {
        self::assertSame('Synaplan, OpenTalk, Ada Lovelace', SpeechOptions::words("  Synaplan\n\nOpenTalk\r\nAda\tLovelace\u{200B} "));
    }

    public function testTooManyWordsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage((string) SpeechOptions::MAX_WORDS);

        SpeechOptions::words(str_repeat('a', SpeechOptions::MAX_WORDS + 1));
    }

    public function testUnsavedValuesReplaceTheSavedOnes(): void
    {
        $options = self::options()->with(['stt_quality' => 'Accurate', 'stt_words' => 'Synaplan']);

        self::assertSame(SpeechOptions::QUALITY_ACCURATE, $options->quality);
        self::assertSame('Synaplan', $options->words);
        self::assertSame(SpeechOptions::SERVER_WHISPER_CPP, $options->server);
        self::assertSame(SpeechOptions::DEFAULT_MODEL, $options->model);
    }

    public function testAnUnsavedValueThatIsNotOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stt_quality');

        self::options()->with(['stt_quality' => 'best']);
    }

    public function testAnEchoOfTheWordsIsRecognisedButSpokenWordsAreNot(): void
    {
        $options = self::options(words: 'Synaplan, OpenTalk, Jitsi, Ada Lovelace');

        self::assertTrue($options->echoesWords('Synaplan, OpenTalk, Jitsi.'));
        self::assertTrue($options->echoesWords('Jitsi, Ada Lovelace, Jitsi, Ada Lovelace.'));
        self::assertFalse($options->echoesWords('Synaplan.'));
        self::assertFalse($options->echoesWords('We use Synaplan with Jitsi today.'));
        self::assertFalse(self::options()->echoesWords('Synaplan OpenTalk Jitsi'));
    }

    public function testAnAnswerFarShorterThanItsWindowLostSpeech(): void
    {
        $options = self::options(words: 'Synaplan, OpenTalk, Jitsi');

        self::assertTrue($options->lostSpeech('', null));
        self::assertTrue($options->lostSpeech('Guten Tag, OpenTalk, Jitsi.', 7.0));
        self::assertFalse($options->lostSpeech('Guten Tag, Synaplan schreibt die Notizen unserer Besprechung mit OpenTalk und Jitsi.', 7.0));
        self::assertFalse($options->lostSpeech('Ja.', 3.0), 'A short reply in a short window.');
        self::assertFalse($options->lostSpeech('Guten Tag.', null), 'Without a length only an empty answer counts.');
        self::assertFalse(self::options()->lostSpeech('', 7.0), 'Without words there is nothing to blame.');
    }

    public function testWordsAreCountedInEveryScript(): void
    {
        self::assertSame(3.0, SpeechOptions::spokenWords('Guten Tag, OpenTalk.'));
        self::assertSame(3.5, SpeechOptions::spokenWords('今日は会議です。'), 'Seven letters, two to a word; the full stop is no letter.');
        self::assertSame(3.5, SpeechOptions::spokenWords('สวัสดีครับ'), 'Thai: seven consonants count, the vowel signs do not.');
        self::assertSame(2.0, SpeechOptions::spokenWords('Synaplan 会議'));
        self::assertSame(0.0, SpeechOptions::spokenWords(' … '));
    }

    public function testWithoutWordsKeepsEverythingElse(): void
    {
        $options = self::options(SpeechOptions::SERVER_API, SpeechOptions::QUALITY_FAST, 'Synaplan', 'whisper-large-v3')->withoutWords();

        self::assertSame(['openai', 'whisper-large-v3', 'fast', ''], [$options->server, $options->model, $options->quality, $options->words]);
    }
}
