<?php

declare(strict_types=1);

namespace App\Tests\Plugin\SynaScriber;

use Plugin\SynaScriber\Service\SessionException;
use Plugin\SynaScriber\Service\WhisperClient;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WhisperClientTest extends PluginTestCase
{
    /**
     * @param array<string, mixed> $body
     */
    private function client(array $body, int $status = 200): WhisperClient
    {
        $http = new MockHttpClient(new MockResponse((string) json_encode($body), ['http_code' => $status]));

        return new WhisperClient($http, $this->settings(), new NullLogger());
    }

    /**
     * @param list<array{0: float, 1: float, 2: string}> $segments start, end (s), text
     *
     * @return array<string, mixed>
     */
    private static function body(array $segments): array
    {
        return [
            'text' => implode('', array_column($segments, 2)),
            'segments' => array_map(static fn (array $s): array => ['start' => $s[0], 'end' => $s[1], 'text' => $s[2], 'no_speech_prob' => 0.01, 'avg_logprob' => -0.2], $segments),
        ];
    }

    public function testSpeechIsJoinedWithPhraseEnds(): void
    {
        $result = $this->client(self::body([[0.3, 1.7, ' Guten Morgen'], [1.9, 3.25, ' zusammen ,'], [3.4, 4.1, ' wir fangen an.']]))->recognize('OggS', 'de');

        self::assertSame('Guten Morgen zusammen, wir fangen an.', $result['text']);
        self::assertNull($result['dropped']);
        self::assertSame([1700, 3250, 4100], $result['segmentEndsMs']);
        self::assertSame(4100, $result['speechEndMs']);
    }

    public function testNoSegmentsIsNoSpeech(): void
    {
        $result = $this->client(['text' => '', 'segments' => []])->recognize('OggS', 'de');

        self::assertSame(['text' => '', 'dropped' => 'no_speech', 'speechEndMs' => null, 'segmentEndsMs' => [], 'language' => null], $result);
    }

    public function testSilencePhrasesAreHallucinations(): void
    {
        foreach ([' Vielen Dank fürs Zuschauen.', ' Untertitel im Auftrag des ZDF, 2021', ' Amen.'] as $phrase) {
            $result = $this->client(self::body([[0.0, 2.0, $phrase]]))->recognize('OggS', 'de');
            self::assertSame('', $result['text'], $phrase);
            self::assertSame('hallucination', $result['dropped'], $phrase);
            self::assertSame([], $result['segmentEndsMs'], $phrase);
        }
    }

    public function testRepetitionLoopIsDropped(): void
    {
        $result = $this->client(self::body([[0.0, 6.0, str_repeat(' ja ja', 6)]]))->recognize('OggS', 'de');

        self::assertSame('hallucination', $result['dropped']);
    }

    public function testUnlikelySpeechIsSkipped(): void
    {
        $body = ['segments' => [['start' => 0.0, 'end' => 1.0, 'text' => ' hm', 'no_speech_prob' => 0.9, 'avg_logprob' => -1.4]]];

        self::assertSame('no_speech', $this->client($body)->recognize('OggS', 'de')['dropped']);
    }

    public function testUnreachableServerIsReported(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => throw new TransportException('connection refused'));
        $client = new WhisperClient($http, $this->settings(), new NullLogger());

        $this->expectException(SessionException::class);
        $this->expectExceptionMessage('did not answer');
        $client->recognize('OggS', 'de');
    }

    public function testServerErrorIsReported(): void
    {
        try {
            $this->client(['error' => 'boom'], 500)->recognize('OggS', 'de');
            self::fail('A 500 must not count as silence.');
        } catch (SessionException $e) {
            self::assertSame('stt_error', $e->errorCode);
        }
    }

    public function testTheModelFieldIsSentWithTheDefaultName(): void
    {
        $sent = $this->recognize();

        self::assertSame('POST', $sent['method']);
        self::assertSame('http://stt.test/v1/audio/transcriptions', $sent['url']);
        self::assertStringContainsString('name="model"'."\r\n\r\n".'whisper'."\r\n", $sent['body']);
        self::assertStringContainsString('name="file"; filename="window.ogg"', $sent['body']);
        self::assertStringContainsString('name="language"'."\r\n\r\n".'de'."\r\n", $sent['body']);
        self::assertNotContains('Authorization', $this->headerNames($sent['headers']));
    }

    public function testTheConfiguredModelAndKeyGoOut(): void
    {
        $sent = $this->recognize(['stt_model' => 'openai/whisper-large-v3-turbo', 'stt_api_key' => 'k-123']);

        self::assertStringContainsString('name="model"'."\r\n\r\n".'openai/whisper-large-v3-turbo'."\r\n", $sent['body']);
        self::assertContains('Authorization: Bearer k-123', $sent['headers']);
    }

    public function testTheSavedSpeechSettingsShapeTheRequest(): void
    {
        $sent = $this->recognize(['stt_quality' => 'accurate', 'stt_words' => 'Synaplan, OpenTalk']);

        self::assertStringContainsString('name="beam_size"'."\r\n\r\n".'5'."\r\n", $sent['body']);
        self::assertStringContainsString('name="prompt"'."\r\n\r\n".'Synaplan, OpenTalk.'."\r\n", $sent['body']);
    }

    public function testAWindowThatOnlyRepeatsTheWordsIsDropped(): void
    {
        [$result, $sent] = $this->exchange(['stt_words' => 'Synaplan, OpenTalk, Jitsi, Ada Lovelace'], [
            self::body([[0.0, 2.0, ' Jitsi, Ada Lovelace, Jitsi, Ada Lovelace.']]),
            ['text' => '', 'segments' => []],
        ]);

        self::assertSame('', $result['text']);
        self::assertSame('hallucination', $result['dropped']);
        self::assertCount(2, $sent, 'An empty answer with the words is asked again without them.');
    }

    public function testWhenTheWordsCostSpeechTheAnswerWithoutThemIsKept(): void
    {
        $full = ' Guten Tag, Sinaplan schreibt die Notizen unserer Besprechung mit Open Talk und Jitsi.';
        [$result, $sent] = $this->exchange(['stt_words' => 'Synaplan, OpenTalk, Jitsi'], [
            self::body([[0.0, 6.9, ' Guten Tag, OpenTalk, Jitsi.']]) + ['duration' => 7.0],
            self::body([[0.0, 5.3, $full]]) + ['duration' => 7.0],
        ]);

        self::assertSame(trim($full), $result['text']);
        self::assertCount(2, $sent);
        self::assertStringContainsString('name="prompt"', $sent[0]);
        self::assertStringNotContainsString('name="prompt"', $sent[1]);
    }

    public function testASegmentOfOnlyListedWordsIsAskedAgainEvenInALongAnswer(): void
    {
        [$result, $sent] = $this->exchange(['stt_words' => 'Synaplan, OpenTalk, Jitsi'], [
            self::body([[0.0, 2.0, ' Wir testen heute'], [2.0, 4.0, ' Synaplan, OpenTalk, Jitsi.'], [4.0, 9.0, ' und das klappt richtig gut mit allen.']]) + ['duration' => 9.0],
            self::body([[0.0, 2.0, ' Wir testen heute'], [2.0, 4.0, ' Sinaplan, Open Talk, Jitsi.'], [4.0, 9.0, ' und das klappt richtig gut mit allen.']]) + ['duration' => 9.0],
        ]);

        self::assertCount(2, $sent, 'Ten words in nine seconds pass the rate, but a dropped echo may have been said.');
        self::assertSame('Wir testen heute Sinaplan, Open Talk, Jitsi. und das klappt richtig gut mit allen.', $result['text']);
    }

    public function testAServerTypedOnThePageGetsTheKeyOnlyOnTheSavedHost(): void
    {
        $sent = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = ['url' => $url, 'key' => in_array('Authorization: Bearer k-123', $options['headers'], true)];

            return new MockResponse((string) json_encode(self::body([[0.0, 1.0, ' Hallo']])));
        });
        $client = new WhisperClient($http, $this->settings(['stt_api_key' => 'k-123']), new NullLogger());

        foreach (['http://STT.test:80', 'http://other.test', 'https://stt.test', 'http://stt.test:8080', 'not a url'] as $url) {
            $client->recognize('OggS', 'de', null, $url);
        }
        $client->recognize('OggS', 'de');

        self::assertSame([true, false, false, false, false, true], array_column($sent, 'key'));
        self::assertSame('http://other.test/v1/audio/transcriptions', $sent[1]['url']);
    }

    public function testTheLengthOfAWavWindowCountsWhenTheServerDoesNotSayIt(): void
    {
        $wav = 'RIFF'.pack('V', 36 + 224000).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', 224000).str_repeat("\0", 224000);
        [$result, $sent] = $this->exchange(['stt_words' => 'Synaplan'], [
            self::body([[0.0, 1.0, ' Guten Tag.']]),
            self::body([[0.0, 5.3, ' Guten Tag, Synaplan schreibt die Notizen unserer Besprechung.']]),
        ], $wav);

        self::assertCount(2, $sent, 'Two words in seven seconds lost speech.');
        self::assertSame('Guten Tag, Synaplan schreibt die Notizen unserer Besprechung.', $result['text']);
    }

    public function testAFullAnswerOrNoWordsMeansOneRequest(): void
    {
        $sentence = ' Guten Tag, Synaplan schreibt die Notizen unserer Besprechung mit OpenTalk und Jitsi.';
        [, $withWords] = $this->exchange(['stt_words' => 'Synaplan'], [self::body([[0.0, 5.3, $sentence]]) + ['duration' => 7.0]]);
        [, $short] = $this->exchange(['stt_words' => 'Synaplan'], [self::body([[0.0, 1.0, ' Ja.']]) + ['duration' => 2.0]]);
        [$silent, $withoutWords] = $this->exchange([], [['text' => '', 'segments' => []]]);

        self::assertCount(1, $withWords);
        self::assertCount(1, $short, 'A short reply in a short window is not suspect.');
        self::assertCount(1, $withoutWords);
        self::assertSame('no_speech', $silent['dropped']);
    }

    public function testTheAnswerWithTheWordsStaysWhenTheSecondIsNoBetter(): void
    {
        [$failed] = $this->exchange(['stt_words' => 'Synaplan'], [self::body([[0.0, 6.9, ' Guten Tag.']]) + ['duration' => 7.0], 500]);
        [$same] = $this->exchange(['stt_words' => 'Synaplan'], [
            self::body([[0.0, 6.9, ' Guten Tag, Synaplan.']]) + ['duration' => 7.0],
            self::body([[0.0, 6.9, ' Guten Tag, Sinaplan.']]) + ['duration' => 7.0],
        ]);

        self::assertSame('Guten Tag.', $failed['text']);
        self::assertSame('Guten Tag, Synaplan.', $same['text']);
    }

    public function testTheLanguageTheServerNamesIsPassedOn(): void
    {
        self::assertSame('fr', $this->client(self::body([[0.0, 1.0, ' Bonjour']]) + ['language' => 'fr'])->recognize('OggS', 'auto')['language']);
        self::assertNull($this->client(self::body([[0.0, 1.0, ' Hallo']]))->recognize('OggS', 'de')['language']);
    }

    public function testTheHealthCheckCarriesTheKey(): void
    {
        $sent = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = ['method' => $method, 'url' => $url, 'headers' => $options['headers']];

            return new MockResponse('ok');
        });

        self::assertTrue((new WhisperClient($http, $this->settings(['stt_api_key' => 'k-123']), new NullLogger()))->healthy());
        self::assertSame('http://stt.test/health', $sent['url']);
        self::assertContains('Authorization: Bearer k-123', $sent['headers']);
    }

    public function testAnApiIsCheckedThroughItsModelList(): void
    {
        $urls = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse('{"data":[]}');
        });

        self::assertTrue((new WhisperClient($http, $this->settings(['stt_model' => 'whisper-large-v3']), new NullLogger()))->healthy());
        self::assertTrue((new WhisperClient($http, $this->settings(['stt_server' => 'openai']), new NullLogger()))->healthy());
        self::assertSame(['http://stt.test/v1/models', 'http://stt.test/v1/models'], $urls);
    }

    public function testAModelNameThatIsNotOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stt_model');

        $this->settings()->update(['stt_model' => 'whisper large']);
    }

    public function testAnEmptyModelFallsBackToTheDefault(): void
    {
        $settings = $this->settings(['stt_model' => 'openai/whisper-large-v3-turbo']);
        $settings->update(['stt_model' => '  ']);

        self::assertSame('whisper', $settings->sttModel());
    }

    public function testAKeyWithALineBreakIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stt_api_key');

        $this->settings()->update(['stt_api_key' => "k-123\r\nX-Injected: 1"]);
    }

    public function testTheKeyIsTrimmed(): void
    {
        $settings = $this->settings();
        $settings->update(['stt_api_key' => " k-123\n"]);

        self::assertSame('k-123', $settings->sttApiKey());
    }

    public function testTheKeyIsASecretOnThePluginPage(): void
    {
        $view = $this->settings(['stt_api_key' => 'k-123'])->publicView();

        self::assertTrue($view['stt_api_key']);
        self::assertSame('whisper', $view['stt_model']);
    }

    /**
     * @param array<string, string> $settings
     *
     * @return array{method: string, url: string, headers: list<string>, body: string}
     */
    private function recognize(array $settings = []): array
    {
        $sent = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = ['method' => $method, 'url' => $url, 'headers' => $options['headers'], 'body' => self::drain($options['body'])];

            return new MockResponse((string) json_encode(['text' => 'Guten Tag', 'segments' => [['text' => ' Guten Tag', 'end' => 1.2, 'no_speech_prob' => 0.0, 'avg_logprob' => -0.2]]]));
        });
        $result = (new WhisperClient($http, $this->settings($settings), new NullLogger()))->recognize('OggS', 'de');
        self::assertSame('Guten Tag', $result['text']);

        return $sent;
    }

    /**
     * One recognition against answers served in turn.
     *
     * @param array<string, string>          $settings
     * @param list<array<string, mixed>|int> $answers  a JSON body, or an HTTP status
     *
     * @return array{0: array{text: string, dropped: string|null, speechEndMs: int|null, segmentEndsMs: list<int>, language: string|null}, 1: list<string>}
     */
    private function exchange(array $settings, array $answers, string $audio = 'OggS'): array
    {
        $sent = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent, &$answers): MockResponse {
            $sent[] = self::drain($options['body']);
            $answer = array_shift($answers) ?? 500;

            return is_int($answer) ? new MockResponse('{}', ['http_code' => $answer]) : new MockResponse((string) json_encode($answer));
        });
        $result = (new WhisperClient($http, $this->settings($settings), new NullLogger()))->recognize($audio, 'de');

        return [$result, $sent];
    }

    /**
     * @param list<string> $headers
     *
     * @return list<string>
     */
    private function headerNames(array $headers): array
    {
        return array_map(static fn (string $line): string => explode(':', $line, 2)[0], $headers);
    }
}
