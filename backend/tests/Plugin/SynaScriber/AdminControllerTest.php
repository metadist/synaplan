<?php

declare(strict_types=1);

namespace App\Tests\Plugin\SynaScriber;

use App\Entity\User;
use Plugin\SynaScriber\Controller\AdminController;
use Plugin\SynaScriber\Service\PartnerSetup;
use Plugin\SynaScriber\Service\ProsodyClient;
use Plugin\SynaScriber\Service\ServiceContacts;
use Plugin\SynaScriber\Service\Settings;
use Plugin\SynaScriber\Service\SpeechLanguages;
use Plugin\SynaScriber\Service\SpeechOptions;
use Plugin\SynaScriber\Service\SpeechTrial;
use Plugin\SynaScriber\Service\WhisperClient;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class AdminControllerTest extends PluginTestCase
{
    private const WAV = "RIFF\x24\x00\x00\x00WAVEfmt ";

    /** @var list<string> bodies of the requests to the speech server */
    private array $sent = [];
    /** @var list<string> */
    private array $urls = [];
    /** @var list<string> */
    private array $files = [];
    private Settings $saved;

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    /**
     * @param array<string, string> $settings
     */
    private function controller(array $settings = [], int $speechStatus = 200): AdminController
    {
        $this->saved = $this->settings($settings);
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($speechStatus): MockResponse {
            if (str_ends_with($url, '/v1/audio/transcriptions')) {
                $this->sent[] = self::drain($options['body'] ?? '');
                $this->urls[] = $url;
            }
            $heard = ['language' => 'de', 'segments' => [['text' => ' Guten Tag', 'end' => 1.0, 'no_speech_prob' => 0.0, 'avg_logprob' => -0.2]]];

            return new MockResponse((string) json_encode($heard), ['http_code' => $speechStatus]);
        });
        $whisper = new WhisperClient($http, $this->saved, new NullLogger());
        $controller = new AdminController(
            $this->saved,
            new ProsodyClient($http, $this->saved, new NullLogger()),
            $whisper,
            new ServiceContacts($this->configRepository()),
            new PartnerSetup('', '', '', ''),
            new SpeechTrial($whisper, $this->saved),
        );
        $controller->setContainer(new Container());

        return $controller;
    }

    private static function admin(): User
    {
        return (new User())->setUserLevel('ADMIN');
    }

    /**
     * @param array<string, string> $fields
     */
    private function recording(array $fields, ?string $audio = self::WAV): Request
    {
        $files = [];
        if (null !== $audio) {
            $path = (string) tempnam(sys_get_temp_dir(), 'syn-try');
            file_put_contents($path, $audio);
            $this->files[] = $path;
            $files['audio'] = new UploadedFile($path, 'try.wav', 'audio/wav', null, true);
        }

        return Request::create('/api/v1/plugins/synascriber/admin/speech/try', 'POST', $fields, [], $files);
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(JsonResponse $response): array
    {
        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }

    public function testOnlyAnAdministratorMayTry(): void
    {
        $controller = $this->controller();

        self::assertSame(403, $controller->trySpeech($this->recording([]), null)->getStatusCode());
        self::assertSame(403, $controller->trySpeech($this->recording([]), new User())->getStatusCode());
        self::assertSame([], $this->sent);
    }

    public function testARecordingIsHeardWithTheUnsavedSettings(): void
    {
        $response = $this->controller()->trySpeech(
            $this->recording(['language' => 'de', 'stt_quality' => 'accurate', 'stt_words' => 'Synaplan']),
            self::admin(),
        );

        self::assertSame(200, $response->getStatusCode());
        $body = self::body($response);
        self::assertSame('Guten Tag', $body['text']);
        self::assertNull($body['dropped']);
        self::assertSame('de', $body['language']);
        self::assertIsInt($body['ms']);
        self::assertCount(1, $this->sent);
        self::assertStringContainsString('name="beam_size"'."\r\n\r\n".'5'."\r\n", $this->sent[0]);
        self::assertStringContainsString('name="prompt"'."\r\n\r\n".'Synaplan.'."\r\n", $this->sent[0]);
        self::assertStringContainsString('name="language"'."\r\n\r\n".'de'."\r\n", $this->sent[0]);
        self::assertSame(SpeechOptions::QUALITY_BALANCED, $this->saved->sttQuality(), 'Trying saves nothing.');
        self::assertSame('', $this->saved->sttWords());
    }

    public function testWithoutAChosenLanguageWhisperCppDetectsIt(): void
    {
        $this->controller()->trySpeech($this->recording([]), self::admin());

        self::assertStringContainsString('name="language"'."\r\n\r\n".'auto'."\r\n", $this->sent[0]);
    }

    public function testAServerAddressTypedButNotSavedIsTried(): void
    {
        $response = $this->controller(['stt_url' => ''])->trySpeech($this->recording(['stt_url' => 'http://new.test/']), self::admin());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['http://new.test/v1/audio/transcriptions'], $this->urls);
        self::assertSame('', $this->saved->sttUrl(), 'Trying saves nothing.');
    }

    public function testATypedAddressThatIsNoUrlIsRefused(): void
    {
        $response = $this->controller()->trySpeech($this->recording(['stt_url' => 'ftp://stt.test']), self::admin());

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $this->sent);
    }

    public function testWithoutARecordingNothingIsSent(): void
    {
        $response = $this->controller()->trySpeech($this->recording([], null), self::admin());

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->sent);
    }

    public function testATooLargeRecordingIsRefused(): void
    {
        $response = $this->controller()->trySpeech($this->recording([], str_repeat('a', SpeechTrial::MAX_BYTES + 1)), self::admin());

        self::assertSame(413, $response->getStatusCode());
        self::assertSame([], $this->sent);
    }

    public function testAValueOrALanguageThatIsNotOneIsRefused(): void
    {
        $controller = $this->controller();

        $quality = $controller->trySpeech($this->recording(['stt_quality' => 'best']), self::admin());
        $language = $controller->trySpeech($this->recording(['language' => 'xx']), self::admin());

        self::assertSame(422, $quality->getStatusCode());
        self::assertSame(422, $language->getStatusCode());
        self::assertSame([], $this->sent);
    }

    public function testASpeechServerErrorIsPassedOn(): void
    {
        $response = $this->controller([], 500)->trySpeech($this->recording([]), self::admin());

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('stt_error', self::body($response)['error']);
    }

    public function testWithoutASpeechServerTheAnswerSaysSo(): void
    {
        $response = $this->controller(['stt_url' => ''])->trySpeech($this->recording([]), self::admin());

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('not_configured', self::body($response)['error']);
    }

    public function testTheStatusListsWhatThePageOffers(): void
    {
        $body = self::body($this->controller()->status(self::admin()));

        self::assertSame(['languages' => SpeechLanguages::CODES, 'maxWords' => SpeechOptions::MAX_WORDS], $body['speech']);
        self::assertSame(SpeechOptions::SERVER_WHISPER_CPP, $body['settings']['stt_server']);
    }
}
