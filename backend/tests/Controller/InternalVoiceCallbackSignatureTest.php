<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Service\Voice\VoiceLiveInternalAuth;
use App\Tests\Support\RouteAccessProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouteCollection;

/**
 * The voice sidecar signs each callback for one session. The same signed
 * callback sent to another session's address is refused, and on its own
 * address it passes the signature check, so the refusal comes from the
 * address and not from a bad signature.
 */
final class InternalVoiceCallbackSignatureTest extends WebTestCase implements RouteAccessProbe
{
    private const SECRET = 'voice-callback-probe-secret-0123456789';
    private const SIGNED_FOR = 999000001;
    private const SENT_TO = 999000002;

    /** Route name => path after the session id, JSON body. */
    private const CALLBACKS = [
        'internal_voice_usage' => ['usage', '{"meter":{}}'],
        'internal_voice_delegate' => ['delegate', '{"question":"What time is it?"}'],
        'internal_voice_artifact' => ['artifacts/1', '{}'],
        'internal_voice_transcript' => ['transcript', '{"turns":[]}'],
        'internal_voice_closed' => ['closed', '{"reason":"user_end"}'],
    ];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        static::getContainer()->set(VoiceLiveInternalAuth::class, new VoiceLiveInternalAuth(self::SECRET, new NullLogger()));
    }

    public static function probedRoutes(RouteCollection $routes): array
    {
        return array_keys(self::CALLBACKS);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function callbacks(): iterable
    {
        foreach (array_keys(self::CALLBACKS) as $route) {
            yield $route => [$route];
        }
    }

    #[DataProvider('callbacks')]
    public function testACallbackSignedForOneSessionIsRefusedForAnother(string $route): void
    {
        [$action, $body] = self::CALLBACKS[$route];
        $signedPath = '/internal/voice/sessions/'.self::SIGNED_FOR.'/'.$action;
        $timestamp = (string) time();
        $signature = self::sign($timestamp, $signedPath, $body);

        $this->post('/internal/voice/sessions/'.self::SENT_TO.'/'.$action, $body, $timestamp, $signature, $route);
        self::assertSame(401, $this->client->getResponse()->getStatusCode(), 'A callback signed for another session was accepted: '.$this->client->getResponse()->getContent());

        $this->assertPassesOnItsOwnAddress($signedPath, $body, $timestamp, $signature, $route);
    }

    /**
     * Synaplan still accepts the older timestamp-and-body form. Moving the
     * method and path into the body must not turn a new signature into an
     * old one for another session.
     */
    #[DataProvider('callbacks')]
    public function testANewSignatureDoesNotPassAsTheOlderForm(string $route): void
    {
        [$action, $body] = self::CALLBACKS[$route];
        $signedPath = '/internal/voice/sessions/'.self::SIGNED_FOR.'/'.$action;
        $timestamp = (string) time();
        $signature = self::sign($timestamp, $signedPath, $body);

        $this->post('/internal/voice/sessions/'.self::SENT_TO.'/'.$action, "POST\n".$signedPath."\n".$body, $timestamp, $signature, $route);
        self::assertSame(401, $this->client->getResponse()->getStatusCode(), 'A new signature passed as the older form for another session: '.$this->client->getResponse()->getContent());

        $this->assertPassesOnItsOwnAddress($signedPath, $body, $timestamp, $signature, $route);
    }

    private static function sign(string $timestamp, string $path, string $body): string
    {
        return hash_hmac('sha256', "v2\n".$timestamp."\nPOST\n".$path."\n".$body, self::SECRET);
    }

    private function assertPassesOnItsOwnAddress(string $path, string $body, string $timestamp, string $signature, string $route): void
    {
        $this->post($path, $body, $timestamp, $signature, $route);
        self::assertNotSame(401, $this->client->getResponse()->getStatusCode(), 'The callback was refused on its own address, so the signature is wrong and the refusal above proves nothing.');
    }

    private function post(string $path, string $body, string $timestamp, string $signature, string $route): void
    {
        $this->client->request('POST', $path, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_VOICE_TIMESTAMP' => $timestamp,
            'HTTP_X_VOICE_SIGNATURE' => $signature,
        ], content: $body);

        self::assertSame($route, $this->client->getRequest()->attributes->get('_route'));
    }
}
