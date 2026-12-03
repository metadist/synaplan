<?php

declare(strict_types=1);

namespace App\Tests\Plugin\SynaScriber;

use Plugin\SynaScriber\Controller\TranscriberCheckController;
use Plugin\SynaScriber\Controller\TranscriberController;
use Plugin\SynaScriber\Service\ProsodyClient;
use Plugin\SynaScriber\Service\ServiceContacts;
use Plugin\SynaScriber\Service\WhisperClient;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class TranscriberCheckControllerTest extends PluginTestCase
{
    private const PROSODY = 'http://prosody.test:5280';

    /** @var list<string> URLs the controller asked for */
    private array $calls = [];

    /**
     * @param array<string, string> $settings
     * @param int|null              $prosodyStatus null: Prosody does not answer
     */
    private function controller(array $settings = [], ?int $prosodyStatus = 200, int $speechStatus = 200): TranscriberCheckController
    {
        $values = $this->settings($settings + ['prosody_url' => self::PROSODY, 'prosody_secret' => 'prosody-test-secret']);
        $http = new MockHttpClient(function (string $method, string $url) use ($prosodyStatus, $speechStatus): MockResponse {
            $this->calls[] = $url;
            if (str_starts_with($url, self::PROSODY)) {
                if (null === $prosodyStatus) {
                    throw new TransportException('Connection refused');
                }

                return new MockResponse(
                    401 === $prosodyStatus ? '{"ok":false,"error":"unauthorized"}' : '{"ok":true,"exists":false,"transcribing":false}',
                    ['http_code' => $prosodyStatus],
                );
            }

            return new MockResponse('{"status":"ok"}', ['http_code' => $speechStatus]);
        });
        $controller = new TranscriberCheckController(
            $values,
            new ProsodyClient($http, $values, new NullLogger()),
            new WhisperClient($http, $values, new NullLogger()),
            new ServiceContacts($this->configRepository()),
        );
        $controller->setContainer(new Container());

        return $controller;
    }

    private static function signed(string $secret = self::SECRET, string $app = ''): Request
    {
        $request = Request::create('/api/v1/plugins/synascriber/public/transcriber/check', 'GET', '' === $app ? [] : ['app' => $app]);
        $request->headers->set(TranscriberController::SECRET_HEADER, $secret);

        return $request;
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

    public function testWithoutAConfiguredSecretNothingIsChecked(): void
    {
        $response = $this->controller(['transcriber_secret' => ''])->check(self::signed(''));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('not_configured', self::body($response)['error']);
        self::assertSame([], $this->calls);
    }

    public function testAWrongSecretLearnsNothing(): void
    {
        $controller = $this->controller();

        self::assertSame(403, $controller->check(Request::create('/'))->getStatusCode());
        $response = $controller->check(self::signed('wrong'));
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['error', 'message'], array_keys(self::body($response)));
        self::assertSame([], $this->calls);
    }

    public function testJitsiThatAcceptsThePluginIsConnected(): void
    {
        $response = $this->controller()->check(self::signed());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['jitsi' => true, 'jitsiConnected' => true, 'opentalk' => false, 'speechConfigured' => true, 'speech' => true], self::body($response));
        self::assertContains(self::PROSODY.'/synascriber/state?room=synaplan-connection-check', $this->calls);
    }

    public function testJitsiThatRefusesTheProsodySecretIsNotConnected(): void
    {
        $body = self::body($this->controller([], 401)->check(self::signed()));

        self::assertTrue($body['jitsi']);
        self::assertFalse($body['jitsiConnected']);
    }

    public function testJitsiThatDoesNotAnswerIsNotConnected(): void
    {
        $body = self::body($this->controller([], null)->check(self::signed()));

        self::assertFalse($body['jitsiConnected']);
        self::assertTrue($body['speech']);
    }

    public function testJitsiOffIsNotAskedAndOpenTalkOnIsReported(): void
    {
        $body = self::body($this->controller(['enabled' => '0', 'opentalk_enabled' => '1'], 500, 503)->check(self::signed()));

        self::assertSame(['jitsi' => false, 'jitsiConnected' => false, 'opentalk' => true, 'speechConfigured' => true, 'speech' => false], $body);
        self::assertSame([], array_filter($this->calls, static fn (string $url): bool => str_starts_with($url, self::PROSODY)));
    }

    public function testWithoutASpeechServerNothingIsProbedAndTheCheckSaysSo(): void
    {
        $body = self::body($this->controller(['stt_url' => ''])->check(self::signed()));

        self::assertFalse($body['speechConfigured']);
        self::assertFalse($body['speech']);
        self::assertSame([], array_filter($this->calls, static fn (string $url): bool => !str_starts_with($url, self::PROSODY)));
    }

    public function testAnAcceptedCheckIsNotedAsThatMeetingAppsLastContact(): void
    {
        $controller = $this->controller();

        self::assertSame(200, $controller->check(self::signed(self::SECRET, 'opentalk'))->getStatusCode());

        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $this->config['contact_opentalk'] ?? '');
        self::assertArrayNotHasKey('contact_jitsi', $this->config);
    }

    public function testARefusedOrUnnamedCheckLeavesNoContact(): void
    {
        $controller = $this->controller();

        $controller->check(self::signed('wrong-secret', 'jitsi'));
        $controller->check(self::signed(self::SECRET, 'element'));
        $controller->check(self::signed(self::SECRET));

        self::assertSame([], array_filter(array_keys($this->config), static fn (string $key): bool => str_starts_with($key, 'contact_')));
    }
}
